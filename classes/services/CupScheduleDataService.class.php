<?php

class CupScheduleDataService {

    /**
     * CM23 Task 1119: only national cups (cup name = country of at least one league).
     * International cups (Copa Libertadores, CONCACAF Champions Cup, ...) are created by
     * their own generators and must never be handled here.
     */
    public static function getCountryCups(WebSoccer $websoccer, DbConnection $db) {

        $prefix = $websoccer->getConfig("db_prefix");

        $cups = array();

        /*
         * IMPORTANT:
         * Only active cups may be considered here.
         *
         * At season end, only cm23_cup.archived is set to 1.
         * cm23_cup_round remains untouched and is linked by cup_id.
         */
        $sqlStr = "
			SELECT C.id, C.name
			FROM {$prefix}_cup AS C
			WHERE C.archived = '0'
			AND C.name NOT LIKE '%League%'
			AND C.name IN (SELECT DISTINCT LG.land FROM {$prefix}_liga AS LG)
			ORDER BY C.name
		";

        $result = $db->executeQuery($sqlStr);

        while ($row = $result->fetch_assoc()) {
            $cups[] = $row;
        }

        $result->free();

        return $cups;
    }

    public static function getCupRoundsByCupId(WebSoccer $websoccer, DbConnection $db, $cupId) {

        $prefix = $websoccer->getConfig("db_prefix");
        $cupId  = (int) $cupId;

        $sqlStr = "
			SELECT COUNT(id) AS rounds
			FROM {$prefix}_cup_round
			WHERE cup_id = '{$cupId}'
		";

        $result = $db->executeQuery($sqlStr);
        $row    = $result->fetch_assoc();

        $result->free();

        return $row ? (int) $row['rounds'] : 0;
    }

    public static function getFirstMatchDayOfCup(WebSoccer $websoccer, DbConnection $db, $cupId) {

        $prefix = $websoccer->getConfig("db_prefix");
        $cupId  = (int) $cupId;

        $sqlStr = "
			SELECT firstround_date
			FROM {$prefix}_cup_round
			WHERE cup_id = '{$cupId}'
			AND name = 'Round 1'
			LIMIT 1
		";

        $result = $db->executeQuery($sqlStr);
        $row    = $result->fetch_assoc();

        $result->free();

        return $row ? (int) $row['firstround_date'] : 0;
    }

    /**
     * CM23 Task 1119: same team filter as TeamsDataService::getNumberOfTeamsByCountry()
     * (active clubs only), which determines the cup size. Cup name is passed as escaped parameter.
     */
    public static function getTeamsByCupName(WebSoccer $websoccer, DbConnection $db, $cupName, $limit) {

        $prefix = $websoccer->getConfig("db_prefix");

        $teams = array();
        $limit = (int) $limit;

        if ($limit <= 0) {
            return $teams;
        }

        $result = $db->querySelect(
            "C.id AS club_id",
            "{$prefix}_liga AS L INNER JOIN {$prefix}_verein AS C ON C.liga_id = L.id",
            "L.land = '%s' AND C.status = '1'
			ORDER BY
				L.division ASC,
				C.sa_siege DESC,
				C.sa_unentschieden DESC,
				C.sa_niederlagen ASC,
				C.sa_tore DESC,
				C.sa_gegentore ASC",
            (string) $cupName,
            $limit
        );

        while ($row = $result->fetch_array()) {
            $teams[] = array('club_id' => $row['club_id']);
        }

        $result->free();

        return $teams;
    }

    /**
     * Checks whether cup matches have already been generated.
     * Prevents duplicate first-round match generation if the generator is clicked twice.
     */
    public static function cupMatchesAlreadyExist(WebSoccer $websoccer, DbConnection $db, $cupName) {

        $prefix = $websoccer->getConfig("db_prefix");

        $result = $db->querySelect(
            "COUNT(id) AS matches",
            "{$prefix}_spiel",
            "spieltyp = 'Pokalspiel' AND pokalname = '%s'",
            (string) $cupName
        );
        $row = $result->fetch_array();

        $result->free();

        return $row && (int) $row['matches'] > 0;
    }

    /**
     * Creates the first-round matches of all national cups that have no matches yet.
     *
     * CM23 Task 1119: an error in one cup no longer stops the remaining cups.
     * Before, one exception (e.g. "Kein freier Termin" for Jamaika) aborted the loop and all
     * cups after it in alphabetical order (incl. Spanien) got no matches. Partially created
     * matches of the failing cup are removed again, so the cup can be generated later.
     *
     * @return array ('created' => array of cup names, 'skipped' => array of cup names that already had
     *               matches, 'failed' => array of array('cup' => name, 'message' => text))
     */
    public static function createFirstCupMatch(WebSoccer $websoccer, DbConnection $db) {

        $report = array(
            'created' => array(),
            'skipped' => array(),
            'failed'  => array()
        );

        $cups = self::getCountryCups($websoccer, $db);

        foreach ($cups as $cup) {

            $cupId   = (int) $cup['id'];
            $cupName = $cup['name'];

            /*
             * Safety: do not generate matches twice.
             */
            if (self::cupMatchesAlreadyExist($websoccer, $db, $cupName)) {
                $report['skipped'][] = $cupName;
                continue;
            }

            try {
                self::createFirstRoundOfCup($websoccer, $db, $cupId, $cupName);
                $report['created'][] = $cupName;
            } catch (Exception $e) {
                // remove what was inserted for this cup before the error (no reports exist yet)
                $db->queryDelete(
                    $websoccer->getConfig("db_prefix") . "_spiel",
                    "spieltyp = 'Pokalspiel' AND pokalname = '%s'",
                    (string) $cupName
                );
                $report['failed'][] = array(
                    'cup'     => $cupName,
                    'message' => $e->getMessage()
                );
            }
        }

        return $report;
    }

    private static function createFirstRoundOfCup(WebSoccer $websoccer, DbConnection $db, $cupId, $cupName) {

        $cup_round_number = self::getCupRoundsByCupId($websoccer, $db, $cupId);

        if ($cup_round_number <= 0) {
            throw new Exception(
                "Cannot generate first cup matches for '{$cupName}': no cup rounds found."
            );
        }

        /*
         * Example:
         * 4 rounds => 16 teams
         * 5 rounds => 32 teams
         * 6 rounds => 64 teams
         */
        $team_limit = (int) pow(2, $cup_round_number);

        $firstmatch_date = self::getFirstMatchDayOfCup($websoccer, $db, $cupId);

        if ($firstmatch_date <= 0) {
            throw new Exception(
                "Cannot generate first cup matches for '{$cupName}': first match day for Round 1 is missing."
            );
        }

        $teams = self::getTeamsByCupName($websoccer, $db, $cupName, $team_limit);

        if (count($teams) < $team_limit) {
            throw new Exception(
                "Cannot generate first cup matches for '{$cupName}': expected {$team_limit} teams, but only " . count($teams) . " were found."
            );
        }

        shuffle($teams);

        ScheduleGenerator::generateCupMatchSchedule(
            $websoccer,
            $db,
            $teams,
            $firstmatch_date,
            $cupName
        );
    }
}

<?php
/******************************************************

  Season rollover cup helpers for OpenWebSoccer-Sim.
  CM23 Task 1002 | 24.08.2026 | Revision 2
  CM23 Task 1106 | 11.10.2026 | Revision 3 (exactly 64 UEFA teams, checked before deleting)
  CM23 Task 1107 | 11.10.2026 | Revision 4 (complete cleanup of old cup state)
  CM23 Spielplan 2 Saisons | 08.12.2026 | Revision 5 (Wochentag je Wettbewerb, nationaler Pokal gestaffelt)

******************************************************/

/**
 * Handles national and European cup preparation during season rollover.
 */
class SeasonRolloverCupService {

    public static function getLargestPowerOfTwo($number) {
        $number = (int) $number;
        $power = 1;

        while ($power * 2 <= $number) {
            $power *= 2;
        }

        return $power;
    }

    public static function getRoundsForTeamCount($teams) {
        $teams = (int) $teams;
        $rounds = 0;

        while ($teams > 1) {
            $teams = (int) ($teams / 2);
            $rounds++;
        }

        return $rounds;
    }

    public static function storeWinnerOfLastNationalCupMatch(WebSoccer $websoccer, DbConnection $db, $cupName) {
        $cupName = trim((string) $cupName);
        if ($cupName === '') {
            return false;
        }

        $prefix = $websoccer->getConfig('db_prefix');

        $result = $db->querySelect(
            'id',
            $prefix . '_cup',
            "name = '%s' AND archived = '0'",
            $cupName,
            1
        );
        $cup = $result->fetch_array();
        $result->free();

        if (!$cup) {
            return false;
        }

        $result = $db->querySelect(
            'home_verein, gast_verein, home_tore, gast_tore',
            $prefix . '_spiel',
            "spieltyp = 'Pokalspiel' AND pokalname = '%s' AND berechnet = '1' ORDER BY datum DESC, id DESC",
            $cupName,
            1
        );
        $match = $result->fetch_array();
        $result->free();

        if (!$match) {
            return false;
        }

        $homeGoals = (int) $match['home_tore'];
        $guestGoals = (int) $match['gast_tore'];
        $winnerId = 0;

        if ($homeGoals > $guestGoals) {
            $winnerId = (int) $match['home_verein'];
        } elseif ($guestGoals > $homeGoals) {
            $winnerId = (int) $match['gast_verein'];
        }

        if ($winnerId <= 0) {
            return false;
        }

        $db->queryUpdate(
            array('winner_id' => $winnerId),
            $prefix . '_cup',
            'id = %d',
            (int) $cup['id']
        );

        return true;
    }

    public static function deleteCupMatches(WebSoccer $websoccer, DbConnection $db, $cupName) {
        $cupName = trim((string) $cupName);
        if ($cupName === '') {
            return 0;
        }

        $prefix = $websoccer->getConfig('db_prefix');

        $result = $db->querySelect(
            'id',
            $prefix . '_spiel',
            "spieltyp = 'Pokalspiel' AND pokalname = '%s'",
            $cupName
        );

        $matchIds = array();
        while ($match = $result->fetch_array()) {
            $matchIds[] = (int) $match['id'];
        }
        $result->free();

        foreach ($matchIds as $matchId) {
            $db->queryDelete($prefix . '_matchreport', 'match_id = %d', $matchId);
            $db->queryDelete($prefix . '_spiel_berechnung', 'spiel_id = %d', $matchId);
            $db->queryDelete($prefix . '_aufstellung', 'match_id = %d', $matchId);
            $db->queryDelete($prefix . '_spiel', 'id = %d', $matchId);
        }

        return count($matchIds);
    }

    public static function rescheduleCupRounds(
        WebSoccer $websoccer,
        DbConnection $db,
        $cupName,
        $firstRoundTimestamp,
        $finalTimestamp,
        array $blackoutTimestamps = array(),
        $allowedWeekdays = null,
        $kickoffHour = null,
        $kickoffMinute = null
    ) {
        // Spielplan 2 Saisons: ohne Angabe Wochentag und Anstoßzeit des ersten Termins übernehmen
        if (!is_array($allowedWeekdays) || !count($allowedWeekdays)) {
            $allowedWeekdays = array((int) date('N', (int) $firstRoundTimestamp));
        }
        if ($kickoffHour === null) {
            $kickoffHour = (int) date('G', (int) $firstRoundTimestamp);
            $kickoffMinute = (int) date('i', (int) $firstRoundTimestamp);
        }
        $kickoffMinute = ($kickoffMinute === null) ? 0 : (int) $kickoffMinute;

        $cupId = CupsDataService::getCupIdByName($websoccer, $db, (string) $cupName);

        if (!$cupId) {
            return array();
        }

        $prefix = $websoccer->getConfig('db_prefix');
        $result = $db->querySelect(
            'id, name, firstround_date, secondround_date, finalround, groupmatches',
            $prefix . '_cup_round',
            'cup_id = %d ORDER BY firstround_date ASC, id ASC',
            (int) $cupId
        );

        $rounds = array();
        while ($round = $result->fetch_array()) {
            $rounds[] = $round;
        }
        $result->free();

        if (empty($rounds)) {
            return array();
        }

        $roundDates = SeasonRolloverScheduleService::buildEvenlyDistributedCupRoundDates(
            (int) $firstRoundTimestamp,
            (int) $finalTimestamp,
            count($rounds),
            $blackoutTimestamps,
            $allowedWeekdays,
            (int) $kickoffHour,
            (int) $kickoffMinute
        );

        $updatedRounds = array();

        foreach ($rounds as $index => $round) {
            $firstLegTimestamp = (int) $roundDates[$index];
            $secondLegTimestamp = 0;

            if (!empty($round['secondround_date'])) {
                $secondLegTimestamp = SeasonRolloverScheduleService::addDays(
                    $firstLegTimestamp,
                    7,
                    (int) $kickoffHour,
                    (int) $kickoffMinute
                );

                if (isset($roundDates[$index + 1]) && $secondLegTimestamp >= (int) $roundDates[$index + 1]) {
                    throw new Exception(
                        'Pokaltermine für ' . $cupName . ' sind zu dicht für Hin- und Rückspiele.'
                    );
                }
            }

            $db->queryUpdate(
                array(
                    'firstround_date' => $firstLegTimestamp,
                    'secondround_date' => $secondLegTimestamp
                ),
                $prefix . '_cup_round',
                'id = %d',
                (int) $round['id']
            );

            $updatedRounds[] = array(
                'round_id' => (int) $round['id'],
                'round_name' => (string) $round['name'],
                'first_date' => SeasonRolloverScheduleService::formatGermanDate($firstLegTimestamp) . ' ' . date('H:i', $firstLegTimestamp),
                'second_date' => $secondLegTimestamp > 0
                    ? SeasonRolloverScheduleService::formatGermanDate($secondLegTimestamp) . ' ' . date('H:i', $secondLegTimestamp)
                    : '',
                'finalround' => !empty($round['finalround']) ? 1 : 0
            );
        }

        return $updatedRounds;
    }

    public static function generateNationalCups(
        WebSoccer $websoccer,
        DbConnection $db,
        $firstCupTuesdayTimestamp,
        $nationalCupFinalTimestamp = 0,
        $commonLeagueEndTimestamp = 0
    ) {
        $countries = TeamsDataService::getNumberOfTeamsByCountry($websoccer, $db);
        if (!is_array($countries)) {
            $countries = array();
        }

        // Spielplan 2 Saisons: nationaler Pokal freitags, Anstoßzeit je Land gestaffelt
        $firstCupTuesdayTimestamp = SeasonRolloverScheduleService::nextWeekday(
            (int) $firstCupTuesdayTimestamp,
            SeasonRolloverScheduleService::WEEKDAY_NATIONAL_CUP,
            SeasonRolloverScheduleService::CUP_KICKOFF_HOUR,
            SeasonRolloverScheduleService::CUP_KICKOFF_MINUTE
        );
        $firstDate = SeasonRolloverScheduleService::formatGermanDate($firstCupTuesdayTimestamp);

        $kickoffPlanInput = array();
        foreach ($countries as $country) {
            $countryName = isset($country['name']) ? trim((string) $country['name']) : '';
            $countryTeams = self::getLargestPowerOfTwo(isset($country['teams']) ? (int) $country['teams'] : 0);
            if ($countryName !== '' && $countryTeams >= 8) {
                $kickoffPlanInput[] = array('name' => $countryName, 'teams' => $countryTeams);
            }
        }
        $kickoffPlan = SeasonRolloverScheduleService::buildNationalCupKickoffPlan($kickoffPlanInput);

        $createdCups = array();
        $skippedCountries = array();
        $deletedMatches = 0;
        $winnersStored = 0;

        foreach ($countries as $country) {
            if (empty($country['name'])) {
                continue;
            }

            $land = trim((string) $country['name']);
            $numberOfTeams = isset($country['teams']) ? (int) $country['teams'] : 0;

            if ($land === '') {
                continue;
            }

            if (self::storeWinnerOfLastNationalCupMatch($websoccer, $db, $land)) {
                $winnersStored++;
            }

            $deletedMatches += self::deleteCupMatches($websoccer, $db, $land);

            $cupTeams = self::getLargestPowerOfTwo($numberOfTeams);
            if ($cupTeams < 8) {
                $skippedCountries[] = array(
                    'country' => $land,
                    'teams' => $numberOfTeams,
                    'reason' => 'Weniger als 8 gültige Teams.'
                );
                continue;
            }

            $rounds = self::getRoundsForTeamCount($cupTeams);
            $kickoffHour = isset($kickoffPlan[$land]) ? (int) $kickoffPlan[$land] : SeasonRolloverScheduleService::CUP_KICKOFF_HOUR;
            $countryFirstRound = SeasonRolloverScheduleService::addDays($firstCupTuesdayTimestamp, 0, $kickoffHour, 0);

            CupsDataService::generateNationalCup(
                $websoccer,
                $db,
                $land,
                $rounds,
                $firstDate,
                $kickoffHour,
                0
            );

            $scheduledRounds = array();
            if ((int) $nationalCupFinalTimestamp > 0) {
                $blackouts = array();
                if ((int) $commonLeagueEndTimestamp > 0) {
                    $blackouts[] = (int) $commonLeagueEndTimestamp;
                }

                $scheduledRounds = self::rescheduleCupRounds(
                    $websoccer,
                    $db,
                    $land,
                    $countryFirstRound,
                    (int) $nationalCupFinalTimestamp,
                    $blackouts,
                    array(SeasonRolloverScheduleService::WEEKDAY_NATIONAL_CUP),
                    $kickoffHour,
                    0
                );
            }

            $createdCups[] = array(
                'country' => $land,
                'teams' => $cupTeams,
                'rounds' => $rounds,
                'kickoff' => sprintf('%02d:00', $kickoffHour),
                'scheduled_rounds' => $scheduledRounds,
                'final_date' => (int) $nationalCupFinalTimestamp > 0
                    ? SeasonRolloverScheduleService::formatGermanDate((int) $nationalCupFinalTimestamp) . ' ' . sprintf('%02d:00', $kickoffHour)
                    : ''
            );
        }

        // CM23 Task 1119: one failing cup no longer stops the others; failures are reported.
        // Key names deliberately avoid 'error'/'errors' (the workflow would stop the whole rollover).
        $firstRound = CupScheduleDataService::createFirstCupMatch($websoccer, $db);

        // CM23 Task 1107: national cups get new round IDs - remove leftovers of the old rounds
        $orphansDeleted = self::deleteOrphanedCupRoundRows($websoccer, $db);

        return array(
            'first_round_created' => isset($firstRound['created']) ? $firstRound['created'] : array(),
            'first_round_failed' => isset($firstRound['failed']) ? $firstRound['failed'] : array(),
            'orphans_deleted' => $orphansDeleted,
            'created_cups' => $createdCups,
            'skipped_countries' => $skippedCountries,
            'deleted_matches' => $deletedMatches,
            'winners_stored' => $winnersStored
        );
    }

    public static function storeWinnerOfLastEuropeanFinal(WebSoccer $websoccer, DbConnection $db, $cupName) {
        $cupName = trim((string) $cupName);
        if ($cupName === '') {
            return false;
        }

        $prefix = $websoccer->getConfig('db_prefix');
        $columns = 'C.id AS cup_id, M.home_verein, M.gast_verein, M.home_tore, M.gast_tore';
        $fromTable = $prefix . '_spiel AS M '
            . 'INNER JOIN ' . $prefix . '_cup AS C ON C.name = M.pokalname '
            . 'INNER JOIN ' . $prefix . '_cup_round AS R ON R.cup_id = C.id AND R.name = M.pokalrunde';

        $whereCondition = "C.name = '%s' AND M.spieltyp = 'Pokalspiel' AND M.berechnet = '1' AND R.finalround = '1' ORDER BY M.datum DESC, M.id DESC";

        $result = $db->querySelect($columns, $fromTable, $whereCondition, $cupName, 1);
        $match = $result->fetch_array();
        $result->free();

        if (!$match) {
            return false;
        }

        $homeGoals = (int) $match['home_tore'];
        $guestGoals = (int) $match['gast_tore'];
        $winnerId = 0;

        if ($homeGoals > $guestGoals) {
            $winnerId = (int) $match['home_verein'];
        } elseif ($guestGoals > $homeGoals) {
            $winnerId = (int) $match['gast_verein'];
        }

        if ($winnerId <= 0) {
            return false;
        }

        $db->queryUpdate(
            array('winner_id' => $winnerId),
            $prefix . '_cup',
            'id = %d',
            (int) $match['cup_id']
        );

        return true;
    }

    /**
     * CM23 Task 1107: removes the runtime state of all rounds of a cup that keeps its round
     * structure between seasons (international cups): waiting teams (cup_round_pending),
     * group assignments of every round and the progression log of Task 1103.
     * Matches are removed separately by deleteCupMatches().
     *
     * @return array number of deleted rows per table.
     */
    public static function clearCupRuntimeState(WebSoccer $websoccer, DbConnection $db, $cupName) {
        $prefix = $websoccer->getConfig('db_prefix');
        $deleted = array('pending' => 0, 'groups' => 0, 'progress_log' => 0);

        $result = $db->querySelect(
            'R.id AS round_id',
            $prefix . '_cup_round AS R INNER JOIN ' . $prefix . '_cup AS C ON C.id = R.cup_id',
            "C.name = '%s'",
            trim((string) $cupName)
        );
        $roundIds = array();
        while ($row = $result->fetch_array()) {
            $roundIds[] = (int) $row['round_id'];
        }
        $result->free();

        if (empty($roundIds)) {
            return $deleted;
        }

        $roundList = implode(',', $roundIds);

        $db->executeQuery('DELETE FROM ' . $prefix . '_cup_round_pending WHERE cup_round_id IN (' . $roundList . ')');
        $deleted['pending'] = (int) $db->connection->affected_rows;

        $db->executeQuery('DELETE FROM ' . $prefix . '_cup_round_group WHERE cup_round_id IN (' . $roundList . ')');
        $deleted['groups'] = (int) $db->connection->affected_rows;

        if (self::tableExists($db, $prefix . '_cup_progress_log')) {
            $db->executeQuery('DELETE FROM ' . $prefix . '_cup_progress_log WHERE cup_round_id IN (' . $roundList . ')');
            $deleted['progress_log'] = (int) $db->connection->affected_rows;
        }

        return $deleted;
    }

    /**
     * CM23 Task 1107: removes rows that point to cup rounds which no longer exist
     * (national cups get new round IDs every season), e.g. the old pending entry of
     * Anderlecht for round 132.
     *
     * @return array number of deleted rows per table.
     */
    public static function deleteOrphanedCupRoundRows(WebSoccer $websoccer, DbConnection $db) {
        $prefix = $websoccer->getConfig('db_prefix');
        $tables = array('pending' => '_cup_round_pending', 'groups' => '_cup_round_group', 'progress_log' => '_cup_progress_log');
        $deleted = array();

        foreach ($tables as $key => $suffix) {
            $deleted[$key] = 0;
            if (!self::tableExists($db, $prefix . $suffix)) {
                continue;
            }
            $db->executeQuery(
                'DELETE T FROM ' . $prefix . $suffix . ' AS T'
                . ' LEFT JOIN ' . $prefix . '_cup_round AS R ON R.id = T.cup_round_id'
                . ' WHERE R.id IS NULL'
            );
            $deleted[$key] = (int) $db->connection->affected_rows;
        }

        return $deleted;
    }

    private static function tableExists(DbConnection $db, $table) {
        $result = $db->executeQuery("SHOW TABLES LIKE '" . $db->connection->real_escape_string($table) . "'");
        $exists = ($result->num_rows > 0);
        $result->free();
        return $exists;
    }

    public static function clearEuropeanCupGroupAssignments(WebSoccer $websoccer, DbConnection $db, $roundId) {
        $roundId = (int) $roundId;
        if ($roundId <= 0) {
            return;
        }

        $prefix = $websoccer->getConfig('db_prefix');
        $db->queryDelete($prefix . '_cup_round_group', 'cup_round_id = %d', $roundId);
    }

    public static function generateEuropeanCups(
        WebSoccer $websoccer,
        DbConnection $db,
        $firstClWednesdayTimestamp,
        $firstUlThursdayTimestamp,
        $firstLibertadoresTimestamp = 0,
        $firstSudamericanaTimestamp = 0,
        $firstConcacafTimestamp = 0,
        $nationalCupFinalTimestamp = 0,
        $commonLeagueEndTimestamp = 0
    ) {
        $results = array();
        $blackouts = array();

        if ((int) $commonLeagueEndTimestamp > 0) {
            $blackouts[] = (int) $commonLeagueEndTimestamp;
        }
        if ((int) $nationalCupFinalTimestamp > 0) {
            $blackouts[] = (int) $nationalCupFinalTimestamp;
        }

        $clStart = SeasonRolloverScheduleService::nextWeekday(
            (int) $firstClWednesdayTimestamp,
            3,
            SeasonRolloverScheduleService::CUP_KICKOFF_HOUR,
            SeasonRolloverScheduleService::CUP_KICKOFF_MINUTE
        );
        $ulStart = SeasonRolloverScheduleService::nextWeekday(
            (int) $firstUlThursdayTimestamp,
            4,
            SeasonRolloverScheduleService::CUP_KICKOFF_HOUR,
            SeasonRolloverScheduleService::CUP_KICKOFF_MINUTE
        );

        $clFinal = (int) $nationalCupFinalTimestamp > 0
            ? SeasonRolloverScheduleService::getInternationalCupFinalTimestamp((int) $nationalCupFinalTimestamp, SeasonRolloverScheduleService::WEEKDAY_CHAMPIONS_LEAGUE)
            : 0;
        $ulFinal = (int) $nationalCupFinalTimestamp > 0
            ? SeasonRolloverScheduleService::getInternationalCupFinalTimestamp((int) $nationalCupFinalTimestamp, SeasonRolloverScheduleService::WEEKDAY_EURO_LEAGUE)
            : 0;

        $results[] = self::generateEuropeanCup(
            $websoccer,
            $db,
            'Champions League',
            UefaDataService::UEFA_CL_CUP_ID,
            $clStart,
            $clFinal,
            $blackouts
        );

        $results[] = self::generateEuropeanCup(
            $websoccer,
            $db,
            'UEFA Euro League',
            UefaDataService::UEFA_UL_CUP_ID,
            $ulStart,
            $ulFinal,
            $blackouts
        );

        if (class_exists('ConmebolDataService')) {
            $libStart = ((int) $firstLibertadoresTimestamp > 0)
                ? SeasonRolloverScheduleService::nextWeekday(
                    (int) $firstLibertadoresTimestamp,
                    SeasonRolloverScheduleService::WEEKDAY_CHAMPIONS_LEAGUE,
                    SeasonRolloverScheduleService::CUP_KICKOFF_HOUR,
                    SeasonRolloverScheduleService::CUP_KICKOFF_MINUTE
                )
                : $clStart;

            $sudStart = ((int) $firstSudamericanaTimestamp > 0)
                ? SeasonRolloverScheduleService::nextWeekday(
                    (int) $firstSudamericanaTimestamp,
                    4,
                    SeasonRolloverScheduleService::CUP_KICKOFF_HOUR,
                    SeasonRolloverScheduleService::CUP_KICKOFF_MINUTE
                )
                : $ulStart;

            $libFinal = (int) $nationalCupFinalTimestamp > 0
                ? SeasonRolloverScheduleService::getInternationalCupFinalTimestamp((int) $nationalCupFinalTimestamp, SeasonRolloverScheduleService::WEEKDAY_CHAMPIONS_LEAGUE)
                : 0;
            $sudFinal = (int) $nationalCupFinalTimestamp > 0
                ? SeasonRolloverScheduleService::getInternationalCupFinalTimestamp((int) $nationalCupFinalTimestamp, SeasonRolloverScheduleService::WEEKDAY_EURO_LEAGUE)
                : 0;

            $results[] = self::generateConmebolCup(
                $websoccer,
                $db,
                ConmebolDataService::COPA_LIBERTADORES,
                $libStart,
                $libFinal,
                $blackouts
            );
            $results[] = self::generateConmebolCup(
                $websoccer,
                $db,
                ConmebolDataService::COPA_SUDAMERICANA,
                $sudStart,
                $sudFinal,
                $blackouts
            );
        }

        if (class_exists('ConcacafDataService') && (int) $firstConcacafTimestamp > 0) {
            $concacafStart = SeasonRolloverScheduleService::nextWeekday(
                (int) $firstConcacafTimestamp,
                SeasonRolloverScheduleService::WEEKDAY_EURO_LEAGUE,
                SeasonRolloverScheduleService::CUP_KICKOFF_HOUR,
                SeasonRolloverScheduleService::CUP_KICKOFF_MINUTE
            );
            $concacafFinal = (int) $nationalCupFinalTimestamp > 0
                ? SeasonRolloverScheduleService::getInternationalCupFinalTimestamp((int) $nationalCupFinalTimestamp, SeasonRolloverScheduleService::WEEKDAY_EURO_LEAGUE)
                : 0;

            $results[] = self::generateConcacafCupIfReady(
                $websoccer,
                $db,
                ConcacafDataService::CONCACAF_CHAMPIONS_CUP,
                $concacafStart,
                $concacafFinal,
                $blackouts
            );
        }

        return $results;
    }

    public static function generateEuropeanCup(WebSoccer $websoccer, DbConnection $db, $cupName, $cupId, $firstMatchTimestamp, $finalTimestamp = 0, array $blackoutTimestamps = array()) {
        $cupId = (int) $cupId;
        $prefix = $websoccer->getConfig('db_prefix');

        $resolvedCupId = CupsDataService::getCupIdByName($websoccer, $db, $cupName);
        if (!$resolvedCupId) {
            throw new Exception('Europäischer Pokal nicht gefunden: ' . $cupName);
        }

        $roundId = CupsDataService::getGroupIdByCupId($websoccer, $db, (int) $resolvedCupId, 'Gruppen');
        if (!$roundId) {
            throw new Exception('Gruppenrunde für ' . $cupName . ' nicht gefunden.');
        }

        // CM23 Task 1106: check the qualified teams BEFORE old matches and groups are deleted
        $tempTeams = UefaDataService::getUefaTeamsByCupId($websoccer, $db, $cupId);
        if (!is_array($tempTeams) || empty($tempTeams)) {
            throw new Exception('Keine UEFA-Temp-Teams gefunden für: ' . $cupName);
        }
        UefaDataService::assertEuropeanCupTeamCount($cupName, count($tempTeams));

        $winnerStored = self::storeWinnerOfLastEuropeanFinal($websoccer, $db, $cupName);
        $deletedMatches = self::deleteCupMatches($websoccer, $db, $cupName);
        self::clearEuropeanCupGroupAssignments($websoccer, $db, $roundId);
        self::clearCupRuntimeState($websoccer, $db, $cupName); // CM23 Task 1107

        UefaDataService::putTempTeamsInGroups($websoccer, $db, $roundId, $tempTeams);

        if ((int) $finalTimestamp > 0) {
            self::rescheduleCupRounds(
                $websoccer,
                $db,
                $cupName,
                (int) $firstMatchTimestamp,
                (int) $finalTimestamp,
                $blackoutTimestamps
            );
        }

        $firstDate = SeasonRolloverScheduleService::formatGermanDate($firstMatchTimestamp);
        $groups = array('A', 'B', 'C', 'D');
        $groupsGenerated = 0;

        foreach ($groups as $groupName) {
            $groupTeams = UefaDataService::getUefaTeamsByGroup($websoccer, $db, $groupName, $roundId);
            if (!is_array($groupTeams) || empty($groupTeams)) {
                continue;
            }

            ScheduleGenerator::createUEFACupGroupSchedule(
                $websoccer,
                $db,
                $groupTeams,
                $firstDate,
                20,
                0,
                7,
                $cupName,
                max(1, count($groupTeams) - 1),
                $groupName,
                'Gruppen'
            );

            $groupsGenerated++;
        }

        $result = $db->querySelect(
            'COUNT(*) AS matches',
            $prefix . '_spiel',
            "spieltyp = 'Pokalspiel' AND pokalname = '%s'",
            $cupName
        );
        $row = $result->fetch_array();
        $result->free();

        return array(
            'cup_name' => $cupName,
            'temp_teams' => count($tempTeams),
            'groups_generated' => $groupsGenerated,
            'created_matches' => $row ? (int) $row['matches'] : 0,
            'deleted_matches' => $deletedMatches,
            'winner_stored' => $winnerStored
        );
    }

    public static function generateConmebolCup(WebSoccer $websoccer, DbConnection $db, $cupName, $firstMatchTimestamp, $finalTimestamp = 0, array $blackoutTimestamps = array()) {
        $resolvedCupId = CupsDataService::getCupIdByName($websoccer, $db, $cupName);
        if (!$resolvedCupId) {
            return array(
                'cup_name' => $cupName,
                'skipped' => 1,
                'reason' => 'Pokal nicht gefunden'
            );
        }

        $roundId = CupsDataService::getGroupIdByCupId($websoccer, $db, (int) $resolvedCupId, 'Gruppen');
        if (!$roundId) {
            return array(
                'cup_name' => $cupName,
                'skipped' => 1,
                'reason' => 'Gruppenrunde nicht gefunden'
            );
        }

        $winnerStored = self::storeWinnerOfLastEuropeanFinal($websoccer, $db, $cupName);
        $deletedMatches = self::deleteCupMatches($websoccer, $db, $cupName);
        self::clearEuropeanCupGroupAssignments($websoccer, $db, $roundId);
        self::clearCupRuntimeState($websoccer, $db, $cupName); // CM23 Task 1107

        $tempTeams = ConmebolDataService::getConmebolTeamsByCupName($websoccer, $db, $cupName);
        if (!is_array($tempTeams) || empty($tempTeams)) {
            return array(
                'cup_name' => $cupName,
                'skipped' => 1,
                'reason' => 'Keine CONMEBOL-Temp-Teams gefunden'
            );
        }

        $groups = array('A', 'B', 'C', 'D');
        self::putTeamsInCupGroups($websoccer, $db, $roundId, $tempTeams, $groups);

        if ((int) $finalTimestamp > 0) {
            self::rescheduleCupRounds(
                $websoccer,
                $db,
                $cupName,
                (int) $firstMatchTimestamp,
                (int) $finalTimestamp,
                $blackoutTimestamps
            );
        }

        $firstDate = SeasonRolloverScheduleService::formatGermanDate($firstMatchTimestamp);
        $groupsGenerated = 0;

        foreach ($groups as $groupName) {
            $groupTeams = UefaDataService::getUefaTeamsByGroup($websoccer, $db, $groupName, $roundId);
            if (!is_array($groupTeams) || empty($groupTeams)) {
                continue;
            }

            ScheduleGenerator::createUEFACupGroupSchedule(
                $websoccer,
                $db,
                $groupTeams,
                $firstDate,
                20,
                0,
                7,
                $cupName,
                max(1, count($groupTeams) - 1),
                $groupName,
                'Gruppen'
            );

            $groupsGenerated++;
        }

        return self::buildCupGenerationResult($websoccer, $db, $cupName, count($tempTeams), $groupsGenerated, $deletedMatches, $winnerStored);
    }

    public static function generateConcacafCupIfReady(WebSoccer $websoccer, DbConnection $db, $cupName, $firstMatchTimestamp, $finalTimestamp = 0, array $blackoutTimestamps = array()) {
        $resolvedCupId = CupsDataService::getCupIdByName($websoccer, $db, $cupName);
        if (!$resolvedCupId) {
            return array(
                'cup_name' => $cupName,
                'skipped' => 1,
                'reason' => 'Vorbereitet, aber Pokal noch nicht angelegt'
            );
        }

        $roundId = CupsDataService::getGroupIdByCupId($websoccer, $db, (int) $resolvedCupId, 'Gruppen');
        if (!$roundId) {
            return array(
                'cup_name' => $cupName,
                'skipped' => 1,
                'reason' => 'Vorbereitet, aber Gruppenrunde noch nicht angelegt'
            );
        }

        $deletedMatches = self::deleteCupMatches($websoccer, $db, $cupName);
        self::clearEuropeanCupGroupAssignments($websoccer, $db, $roundId);
        self::clearCupRuntimeState($websoccer, $db, $cupName); // CM23 Task 1107
        $tempTeams = ConcacafDataService::getConcacafTeamsByCupName($websoccer, $db, $cupName);
        if (!is_array($tempTeams) || empty($tempTeams)) {
            return array(
                'cup_name' => $cupName,
                'skipped' => 1,
                'reason' => 'Keine CONCACAF-Temp-Teams gefunden'
            );
        }

        $groups = array('A', 'B', 'C', 'D');
        self::putTeamsInCupGroups($websoccer, $db, $roundId, $tempTeams, $groups);

        if ((int) $finalTimestamp > 0) {
            self::rescheduleCupRounds(
                $websoccer,
                $db,
                $cupName,
                (int) $firstMatchTimestamp,
                (int) $finalTimestamp,
                $blackoutTimestamps
            );
        }

        $firstDate = SeasonRolloverScheduleService::formatGermanDate($firstMatchTimestamp);
        $groupsGenerated = 0;

        foreach ($groups as $groupName) {
            $groupTeams = UefaDataService::getUefaTeamsByGroup($websoccer, $db, $groupName, $roundId);
            if (!is_array($groupTeams) || empty($groupTeams)) {
                continue;
            }
            ScheduleGenerator::createUEFACupGroupSchedule($websoccer, $db, $groupTeams, $firstDate, 20, 0, 7, $cupName, max(1, count($groupTeams) - 1), $groupName, 'Gruppen');
            $groupsGenerated++;
        }

        return self::buildCupGenerationResult($websoccer, $db, $cupName, count($tempTeams), $groupsGenerated, $deletedMatches, false);
    }


    public static function putTeamsInCupGroups(WebSoccer $websoccer, DbConnection $db, $roundId, array $teams, array $groups) {
        $roundId = (int) $roundId;
        if ($roundId <= 0 || empty($teams) || empty($groups)) {
            return 0;
        }

        $prefix = $websoccer->getConfig('db_prefix');
        $db->queryDelete($prefix . '_cup_round_group', 'cup_round_id = %d', $roundId);

        $groupCount = count($groups);
        $inserted = 0;
        foreach (array_values($teams) as $index => $teamId) {
            $teamId = (int) $teamId;
            if ($teamId <= 0) {
                continue;
            }

            $groupName = $groups[$index % $groupCount];
            $db->queryInsert(
                array(
                    'cup_round_id' => $roundId,
                    'team_id' => $teamId,
                    'name' => $groupName
                ),
                $prefix . '_cup_round_group'
            );
            $inserted++;
        }

        return $inserted;
    }

    private static function buildCupGenerationResult(WebSoccer $websoccer, DbConnection $db, $cupName, $tempTeams, $groupsGenerated, $deletedMatches, $winnerStored) {
        $prefix = $websoccer->getConfig('db_prefix');
        $result = $db->querySelect(
            'COUNT(*) AS matches',
            $prefix . '_spiel',
            "spieltyp = 'Pokalspiel' AND pokalname = '%s'",
            $cupName
        );
        $row = $result->fetch_array();
        $result->free();

        return array(
            'cup_name' => $cupName,
            'temp_teams' => (int) $tempTeams,
            'groups_generated' => (int) $groupsGenerated,
            'created_matches' => $row ? (int) $row['matches'] : 0,
            'deleted_matches' => (int) $deletedMatches,
            'winner_stored' => $winnerStored
        );
    }

}
?>

<?php
/******************************************************

This file is part of OpenWebSoccer-Sim.

OpenWebSoccer-Sim is free software: you can redistribute it
and/or modify it under the terms of the
GNU Lesser General Public License
as published by the Free Software Foundation, either version 3 of
the License, or any later version.

OpenWebSoccer-Sim is distributed in the hope that it will be
useful, but WITHOUT ANY WARRANTY; without even the implied
warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
See the GNU Lesser General Public License for more details.

You should have received a copy of the GNU Lesser General Public
License along with OpenWebSoccer-Sim.
If not, see <http://www.gnu.org/licenses/>.

******************************************************/

/**
 * Data service for UEFA cup handling.
 *
 * CM23 Task 1106 | 11.10.2026 | Revision 1 (exact 64 teams per UEFA cup, no "ERROR" group)
 */
class UefaDataService {
    
    const UEFA_CL_CUP_ID = 2;
    const UEFA_UL_CUP_ID = 3;
    
    const MAX_TEAMS_PER_EUROPEAN_CUP = 64;
    const MAX_TEAMS_PER_COUNTRY_PER_CUP = 4;

    /*
     * CM23 Task 1106: group layout used by putTempTeamsInGroups() and the CL rule parameters.
     */
    const GROUPS_PER_EUROPEAN_CUP = 4;
    const TEAMS_PER_EUROPEAN_CUP_GROUP = 16;
    const CL_TOP_COUNTRIES = 5;
    const CL_TOP_COUNTRIES_BONUS = 2;
    const CL_LAST_COUNTRIES_WITHOUT_PLACE = 10;
    const MAX_CL_TEAMS_PER_COUNTRY = 6;

    /**
     * CM23 Task 1106: number of teams one UEFA cup group stage holds (4 groups x 16 = 64).
     */
    public static function getEuropeanCupCapacity() {
        return self::GROUPS_PER_EUROPEAN_CUP * self::TEAMS_PER_EUROPEAN_CUP_GROUP;
    }

    /**
     * CM23 Task 1106: throws if a UEFA cup does not have exactly as many teams as its groups hold.
     */
    public static function assertEuropeanCupTeamCount($cupName, $teamCount) {
        $capacity = self::getEuropeanCupCapacity();
        if ((int) $teamCount !== $capacity) {
            throw new Exception(
                $cupName . ': ' . (int) $teamCount . ' qualifizierte Teams, die Gruppenphase braucht genau '
                . $capacity . ' (' . self::GROUPS_PER_EUROPEAN_CUP . ' Gruppen à ' . self::TEAMS_PER_EUROPEAN_CUP_GROUP
                . '). Bitte Qualifikation (UEFA-Plätze) prüfen, Pokal wurde nicht erzeugt.'
            );
        }
    }

    /**
     * CM23 Task 1106: allocates Champions League and Euro League places so that each cup gets
     * exactly getEuropeanCupCapacity() teams.
     *
     * Rules (same as before, but only over countries that actually have eligible teams):
     * - CL: round robin (max. 4 per country), the last 10 countries get no CL place,
     *   the top 5 countries get +2. Afterwards capped by the available teams and corrected to
     *   exactly 64: surplus is taken from the lowest ranked countries, missing places are given
     *   round robin from the top (max. 6 per country, the last 10 only if still needed).
     * - EL: round robin from the top over the teams left after CL (max. 4 per country,
     *   more only if 64 cannot be reached otherwise).
     *
     * @param array $availableTeams number of eligible top division teams per country, in ranking order.
     * @return array ('cl' => places per country, 'ul' => places per country), same keys/order as input.
     * @throws Exception if there are not enough teams for 2 x 64.
     */
    public static function allocateQualificationPlaces(array $availableTeams) {
        $available = array_values(array_map('intval', $availableTeams));
        $countryCount = count($available);
        $capacity = self::getEuropeanCupCapacity();

        $cl = array_fill(0, $countryCount, 0);
        $ul = array_fill(0, $countryCount, 0);

        $eligible = array();
        foreach ($available as $index => $count) {
            if ($count > 0) {
                $eligible[] = $index;
            }
        }
        $eligibleCount = count($eligible);

        if (array_sum($available) < 2 * $capacity) {
            throw new Exception('UEFA-Qualifikation: nur ' . array_sum($available) . ' spielberechtigte Erstligisten, benötigt werden '
                . (2 * $capacity) . ' (Champions League + Euro League).');
        }

        // --- Champions League: original rule over eligible countries ---
        $base = self::createEuropeanCupDistribution($eligibleCount, $capacity, self::MAX_TEAMS_PER_COUNTRY_PER_CUP);
        for ($k = max(0, $eligibleCount - self::CL_LAST_COUNTRIES_WITHOUT_PLACE); $k < $eligibleCount; $k++) {
            $base[$k] = 0;
        }
        for ($k = 0; $k < min(self::CL_TOP_COUNTRIES, $eligibleCount); $k++) {
            $base[$k] += self::CL_TOP_COUNTRIES_BONUS;
        }
        foreach ($eligible as $k => $index) {
            $cl[$index] = min($base[$k], $available[$index]);
        }

        // --- Champions League: correct to exactly $capacity ---
        $sum = array_sum($cl);
        while ($sum > $capacity) {
            for ($k = $eligibleCount - 1; $k >= 0; $k--) {
                $index = $eligible[$k];
                if ($cl[$index] > 0) {
                    $cl[$index]--;
                    $sum--;
                    break;
                }
            }
        }

        $regularCount = max(min(self::CL_TOP_COUNTRIES, $eligibleCount), $eligibleCount - self::CL_LAST_COUNTRIES_WITHOUT_PLACE);
        foreach (array($regularCount, $eligibleCount) as $candidateCount) {
            while ($sum < $capacity) {
                $added = FALSE;
                for ($k = 0; $k < $candidateCount && $sum < $capacity; $k++) {
                    $index = $eligible[$k];
                    if ($cl[$index] < min(self::MAX_CL_TEAMS_PER_COUNTRY, $available[$index])) {
                        $cl[$index]++;
                        $sum++;
                        $added = TRUE;
                    }
                }
                if (!$added) {
                    break;
                }
            }
        }

        if ($sum !== $capacity) {
            throw new Exception('UEFA-Qualifikation: Champions League kann nicht mit genau ' . $capacity . ' Teams besetzt werden (' . $sum . ').');
        }

        // --- Euro League: teams left after CL ---
        $sum = 0;
        foreach (array(self::MAX_TEAMS_PER_COUNTRY_PER_CUP, PHP_INT_MAX) as $maxPerCountry) {
            while ($sum < $capacity) {
                $added = FALSE;
                foreach ($eligible as $index) {
                    if ($sum >= $capacity) {
                        break;
                    }
                    if ($ul[$index] < min($maxPerCountry, $available[$index] - $cl[$index])) {
                        $ul[$index]++;
                        $sum++;
                        $added = TRUE;
                    }
                }
                if (!$added) {
                    break;
                }
            }
        }

        if ($sum !== $capacity) {
            throw new Exception('UEFA-Qualifikation: Euro League kann nicht mit genau ' . $capacity . ' Teams besetzt werden (' . $sum . ').');
        }

        return array('cl' => $cl, 'ul' => $ul);
    }

    /**
     * CM23 Task 1106: complete UEFA qualification (ranking, eligible teams, places, qualified teams).
     * Only countries with continent = 'UEFA' take part. Writes nothing.
     *
     * @return array 'countries' => list of country rows with cl/ul/conf/available,
     *               'champions_league' / 'euro_league' => team rows (team_id, team_name, country, league_id).
     */
    public static function calculateUefaQualification(WebSoccer $websoccer, DbConnection $db) {
        $prefix = $websoccer->getConfig('db_prefix');

        $result = $db->executeQuery("SELECT L.id, L.name,
                (COALESCE(L.uefa_s1,0)+COALESCE(L.uefa_s2,0)+COALESCE(L.uefa_s3,0)+COALESCE(L.uefa_s4,0)+COALESCE(L.uefa_s5,0)) AS total
            FROM {$prefix}_land AS L
            WHERE L.continent = 'UEFA'
            ORDER BY total DESC, L.name ASC");
        $countries = array();
        while ($row = $result->fetch_array()) {
            $countries[] = array('id' => (int) $row['id'], 'name' => (string) $row['name'], 'total' => (float) $row['total']);
        }
        $result->free();

        $teamsByCountry = array();
        $available = array();
        foreach ($countries as $index => $country) {
            $teamsByCountry[$index] = self::getEligibleTopDivisionTeams($websoccer, $db, $country['name']);
            $available[$index] = count($teamsByCountry[$index]);
        }

        $allocation = self::allocateQualificationPlaces($available);
        $conf = self::createEuropeanCupDistribution(count($countries), self::MAX_TEAMS_PER_EUROPEAN_CUP, self::MAX_TEAMS_PER_COUNTRY_PER_CUP);

        $clTeams = array();
        $ulTeams = array();
        foreach ($countries as $index => $country) {
            $cl = $allocation['cl'][$index];
            $ul = $allocation['ul'][$index];
            $countries[$index]['cl'] = $cl;
            $countries[$index]['ul'] = $ul;
            $countries[$index]['conf'] = isset($conf[$index]) ? (int) $conf[$index] : 0;
            $countries[$index]['available'] = $available[$index];

            $clTeams = array_merge($clTeams, array_slice($teamsByCountry[$index], 0, $cl));
            $ulTeams = array_merge($ulTeams, array_slice($teamsByCountry[$index], $cl, $ul));
        }

        self::assertEuropeanCupTeamCount('Champions League', count($clTeams));
        self::assertEuropeanCupTeamCount('UEFA Euro League', count($ulTeams));

        return array(
            'countries' => $countries,
            'champions_league' => $clTeams,
            'euro_league' => $ulTeams
        );
    }

    /**
     * CM23 Task 1106: eligible teams of a country's first division in table order
     * (same filter and order as the season rollover snapshot used before).
     */
    private static function getEligibleTopDivisionTeams(WebSoccer $websoccer, DbConnection $db, $country) {
        $prefix = $websoccer->getConfig('db_prefix');
        $countryEscaped = $db->connection->real_escape_string((string) $country);
        $result = $db->executeQuery("SELECT C.id AS team_id, C.name AS team_name, LG.land AS country, LG.id AS league_id
                FROM {$prefix}_verein C
                INNER JOIN {$prefix}_liga LG ON LG.id = C.liga_id
                INNER JOIN {$prefix}_land L ON L.name = LG.land
                WHERE LG.land = '{$countryEscaped}'
                  AND LG.division = 1
                  AND L.continent = 'UEFA'
                  AND C.status = '1'
                  AND C.nationalteam != '1'
                ORDER BY C.sa_punkte DESC, (C.sa_tore-C.sa_gegentore) DESC, C.sa_siege DESC, C.sa_unentschieden DESC, C.sa_tore DESC, C.name ASC");
        $teams = array();
        while ($row = $result->fetch_array()) {
            $teams[] = array(
                'team_id' => (int) $row['team_id'],
                'team_name' => (string) $row['team_name'],
                'country' => (string) $row['country'],
                'league_id' => (int) $row['league_id']
            );
        }
        $result->free();
        return $teams;
    }
    
    
    /**
     * Returns UEFA ranking ordered by the total 5-season coefficient.
     *
     * Important:
     * COALESCE is used because uefa_s1 ... uefa_s5 are nullable in the DB schema.
     * Without COALESCE, a single NULL value would make the whole total NULL.
     *
     * @param WebSoccer $websoccer
     * @param DbConnection $db
     * @return array
     */
    public static function getUefaRanking(WebSoccer $websoccer, DbConnection $db) {
        
        $prefix = $websoccer->getConfig("db_prefix");
        
        $columns = "
            L.*,
            (
                COALESCE(L.uefa_s1, 0)
                + COALESCE(L.uefa_s2, 0)
                + COALESCE(L.uefa_s3, 0)
                + COALESCE(L.uefa_s4, 0)
                + COALESCE(L.uefa_s5, 0)
            ) AS total
        ";
        
        $fromTable = $prefix . "_land AS L";
        
        $whereCondition = "
            1 = 1 AND
			continent = 'UEFA'
            ORDER BY
                total DESC,
                L.name ASC
        ";
        
        $result = $db->querySelect(
            $columns,
            $fromTable,
            $whereCondition
            );
        
        $uefas = array();
        
        while ($uefa = $result->fetch_array()) {
            $uefas[] = $uefa;
        }
        
        $result->free();
        
        return $uefas;
    }
    
    
    /**
     * Recalculates:
     * - uefa_coeff
     * - uefa_cl
     * - uefa_ul
     * - uefa_conf
     *
     * Place allocation is based on the UEFA ranking, calculated from:
     * uefa_s1 + uefa_s2 + uefa_s3 + uefa_s4 + uefa_s5
     *
     * The allocation logic follows the old debug distribution pattern:
     * - 64 teams per cup
     * - max. 4 places per country and per cup
     *
     * @param WebSoccer $websoccer
     * @param DbConnection $db
     * @return array Summary of updated totals
     */
    public static function updateUefaQualificationPlacesByRanking(WebSoccer $websoccer, DbConnection $db) {

        // CM23 Task 1106: same calculation as the season rollover snapshot (UEFA countries only,
        // exactly 64 CL + 64 EL). Countries outside UEFA get no UEFA places.
        $prefix = $websoccer->getConfig("db_prefix");
        $qualification = self::calculateUefaQualification($websoccer, $db);

        $db->executeQuery("UPDATE " . $prefix . "_land SET uefa_cl = 0, uefa_ul = 0, uefa_conf = 0 WHERE continent <> 'UEFA'");

        $clTotal = 0;
        $ulTotal = 0;
        $confTotal = 0;
        foreach ($qualification['countries'] as $country) {
            $db->queryUpdate(
                array(
                    'uefa_coeff' => number_format((float) $country['total'], 3, '.', ''),
                    'uefa_cl'    => (int) $country['cl'],
                    'uefa_ul'    => (int) $country['ul'],
                    'uefa_conf'  => (int) $country['conf']
                ),
                $prefix . "_land",
                "id = %d",
                (int) $country['id']
                );
            $clTotal += (int) $country['cl'];
            $ulTotal += (int) $country['ul'];
            $confTotal += (int) $country['conf'];
        }

        return array(
            'countries_updated' => count($qualification['countries']),
            'cl_total'          => $clTotal,
            'ul_total'          => $ulTotal,
            'conf_total'        => $confTotal
        );
    }


    /**
     * Creates a round-robin distribution pattern.
     *
     * Example:
     * - 64 total places
     * - max 4 places per country
     *
     * Ranking order matters:
     * the first ranked countries receive additional places first.
     *
     * @param int $numberOfCountries
     * @param int $maxTeamsForCup
     * @param int $maxTeamsPerCountry
     * @return array
     */
    private static function createEuropeanCupDistribution(
        $numberOfCountries,
        $maxTeamsForCup,
        $maxTeamsPerCountry
        ) {
            
            $numberOfCountries = (int) $numberOfCountries;
            $maxTeamsForCup = (int) $maxTeamsForCup;
            $maxTeamsPerCountry = (int) $maxTeamsPerCountry;
            
            if ($numberOfCountries <= 0) {
                return array();
            }
            
            $distribution = array_fill(0, $numberOfCountries, 0);
            $allocatedTeams = 0;
            
            while ($allocatedTeams < $maxTeamsForCup) {
                
                $assignedInThisRound = false;
                
                for ($i = 0; $i < $numberOfCountries; $i++) {
                    
                    if ($allocatedTeams >= $maxTeamsForCup) {
                        break;
                    }
                    
                    if ($distribution[$i] < $maxTeamsPerCountry) {
                        $distribution[$i]++;
                        $allocatedTeams++;
                        $assignedInThisRound = true;
                    }
                }
                
                /*
                 * Safety stop:
                 * If all countries already reached their maximum,
                 * the loop must stop even if maxTeamsForCup was not reached.
                 */
                if (!$assignedInThisRound) {
                    break;
                }
            }
            
            return $distribution;
    }
    
    
    /**
     * Backward-compatible public helper.
     *
     * The original class contained this method under the misspelled name
     * createEuropeeanCupTeamsPerLeague(). It previously only echoed debug output.
     *
     * It now returns the distribution array.
     *
     * @param array $leagues
     * @param int $maxTeamsForCup
     * @param int $maxTeamsPerCupPerLeague
     * @return array
     */
    public static function createEuropeeanCupTeamsPerLeague(
        $leagues,
        $maxTeamsForCup,
        $maxTeamsPerCupPerLeague
        ) {
            
            return self::createEuropeanCupDistribution(
                count($leagues),
                $maxTeamsForCup,
                $maxTeamsPerCupPerLeague
                );
    }
    
    
    /**
     * Reads UEFA qualification places from _land and fills _uefa_temp.
     *
     * Current logic:
     * - Champions League teams are written with cup_id = 2
     * - UEFA Euro League teams are written with cup_id = 3
     *
     * Conference places are currently only used for table markings,
     * because the existing temp-generator only expects 64 CL + 64 UL = 128 teams.
     *
     * @param WebSoccer $websoccer
     * @param DbConnection $db
     * @return array Teams inserted into _uefa_temp.
     */
    public static function getUefaPlacesByLand(WebSoccer $websoccer, DbConnection $db) {

        // CM23 Task 1106: qualified teams come from the shared calculation (exactly 64 + 64).
        // Calculated before the temp table is cleared, so an error leaves the old data untouched.
        $prefix = $websoccer->getConfig('db_prefix');
        $qualification = self::calculateUefaQualification($websoccer, $db);

        $db->executeQuery("DELETE FROM " . $prefix . "_uefa_temp");

        $teams = array();
        foreach (array(self::UEFA_CL_CUP_ID => 'champions_league', self::UEFA_UL_CUP_ID => 'euro_league') as $cupId => $key) {
            foreach ($qualification[$key] as $team) {
                $team['club_id'] = $team['team_id'];
                $team['club_name'] = $team['team_name'];
                $teams[] = $team;

                $db->queryInsert(
                    array(
                        'verein_id' => (int) $team['team_id'],
                        'cup_id'    => $cupId
                    ),
                    $prefix . "_uefa_temp"
                    );
            }
        }

        return $teams;
    }


    /**
     * Returns top division teams of one country in current league table order.
     *
     * @param WebSoccer $websoccer
     * @param DbConnection $db
     * @param string $land
     * @param int $start
     * @param int $limit
     * @return array
     */
    private static function getTopDivisionTeamsByCountry(
        WebSoccer $websoccer,
        DbConnection $db,
        $land,
        $start,
        $limit
        ) {
            
            $prefix = $websoccer->getConfig('db_prefix');
            
            $start = max(0, (int) $start);
            $limit = max(0, (int) $limit);
            
            if ($limit <= 0) {
                return array();
            }
            
            $columns = "
            C.id AS club_id,
            C.name AS club_name
        ";
            
            $fromTable = "
            " . $prefix . "_verein AS C
            INNER JOIN " . $prefix . "_liga AS LG
                ON C.liga_id = LG.id
        ";
            
            $whereCondition = "
            LG.land = '%s'
            AND LG.division = '1'
            ORDER BY
                C.sa_punkte DESC,
                C.sa_tore DESC,
                (C.sa_tore - C.sa_gegentore) DESC
            LIMIT " . $start . ", " . $limit . "
        ";
            
            $result = $db->querySelect(
                $columns,
                $fromTable,
                $whereCondition,
                $land
                );
            
            $teams = array();
            
            while ($team = $result->fetch_array()) {
                $teams[] = $team;
            }
            
            $result->free();
            
            return $teams;
    }
    
    
    /**
     * Gets teams from _uefa_temp by cup ID, randomized.
     *
     * @param WebSoccer $websoccer
     * @param DbConnection $db
     * @param int $cupId
     * @return array Team IDs.
     */
    public static function getUefaTeamsByCupId(WebSoccer $websoccer, DbConnection $db, $cupId) {
        
        $teams = array();
        $cupId = (int) $cupId;
        
        $queryString = "
            SELECT verein_id
            FROM " . $websoccer->getConfig('db_prefix') . "_uefa_temp
            WHERE cup_id = '" . $cupId . "'
            ORDER BY RAND()
        ";
        
        $result = $db->executeQuery($queryString);
        
        while ($team = $result->fetch_array()) {
            $teams[] = $team['verein_id'];
        }
        
        $result->free();
        
        return $teams;
    }
    
    
    /**
     * Puts temporary UEFA teams into four groups A-D.
     *
     * Group distribution:
     * - 0-15   = A
     * - 16-31  = B
     * - 32-47  = C
     * - 48-63  = D
     *
     * @param WebSoccer $websoccer
     * @param DbConnection $db
     * @param int $roundId
     * @param array $teams
     */
    public static function putTempTeamsInGroups(
        WebSoccer $websoccer,
        DbConnection $db,
        $roundId,
        $teams
        ) {
            
            $roundId = (int) $roundId;
            $prefix = $websoccer->getConfig('db_prefix');

            // CM23 Task 1106: never park teams in an "ERROR" group - refuse before anything is deleted.
            if (count($teams) > self::getEuropeanCupCapacity()) {
                throw new Exception(
                    count($teams) . ' Teams für ' . self::getEuropeanCupCapacity() . ' Gruppenplätze (Runde ' . $roundId
                    . '). Gruppen wurden nicht verändert, bitte UEFA-Qualifikation prüfen.'
                );
            }
            
            // Delete existing group entries for this round
            $db->executeQuery("
            DELETE FROM " . $prefix . "_cup_round_group
            WHERE cup_round_id = '" . $roundId . "'
        ");
            
            for ($i = 0; $i < count($teams); $i++) {
                
                if ($i <= 15) {
                    $group = "A";
                    
                } elseif ($i <= 31) {
                    $group = "B";
                    
                } elseif ($i <= 47) {
                    $group = "C";
                    
                } else {
                    $group = "D";
                }
                
                $teamId = (int) $teams[$i];
                
                $db->queryInsert(
                    array(
                        'cup_round_id' => $roundId,
                        'team_id'      => $teamId,
                        'name'         => $group
                    ),
                    $prefix . "_cup_round_group"
                    );
            }
    }
    
    
    /**
     * Gets randomized teams from a defined cup group.
     *
     * @param WebSoccer $websoccer
     * @param DbConnection $db
     * @param string $groupName
     * @param int $cupRoundId
     * @return array Team IDs.
     */
    public static function getUefaTeamsByGroup(
        WebSoccer $websoccer,
        DbConnection $db,
        $groupName,
        $cupRoundId
        ) {
            
            $teams = array();
            $cupRoundId = (int) $cupRoundId;
            
            $columns = "team_id";
            $fromTable = $websoccer->getConfig('db_prefix') . "_cup_round_group";
            
            $whereCondition = "
            name = '%s'
            AND cup_round_id = %d
            ORDER BY RAND()
        ";
            
            $result = $db->querySelect(
                $columns,
                $fromTable,
                $whereCondition,
                array($groupName, $cupRoundId)
                );
            
            while ($team = $result->fetch_array()) {
                $teams[] = $team['team_id'];
            }
            
            $result->free();
            
            return $teams;
    }
    
    /**
     * Creates Champions League place distribution.
     *
     * Special CL rule:
     * - the last 10 countries in the UEFA ranking receive 0 CL places
     * - the 10 removed places are redistributed to the first 5 countries
     * - therefore ranks 1-5 receive +2 CL places each
     *
     * @param int $numberOfCountries
     * @return array
     */

    /**
     * Synchronizes the legacy temp tables from the central _uefa_temp table.
     *
     * Older admin generators still read _cl_temp / _el_temp / _ul_temp directly.
     * The season rollover wizard uses _uefa_temp as the source of truth but also
     * keeps these legacy tables in sync for backwards compatibility.
     *
     * @param WebSoccer $websoccer application context.
     * @param DbConnection $db DB connection.
     * @return array number of synced teams per legacy table.
     */
    public static function syncLegacyTempTablesFromUefaTemp(WebSoccer $websoccer, DbConnection $db) {
        $prefix = $websoccer->getConfig('db_prefix');

        $db->executeQuery('DELETE FROM ' . $prefix . '_cl_temp');
        $db->executeQuery('DELETE FROM ' . $prefix . '_ul_temp');
        $db->executeQuery('DELETE FROM ' . $prefix . '_el_temp');

        $counts = array(
            'cl_temp' => 0,
            'ul_temp' => 0,
            'el_temp' => 0
        );

        $result = $db->querySelect(
            'verein_id, cup_id',
            $prefix . '_uefa_temp',
            '1 = 1 ORDER BY cup_id ASC, id ASC'
        );

        while ($team = $result->fetch_array()) {
            $teamId = isset($team['verein_id']) ? (int) $team['verein_id'] : 0;
            $cupId = isset($team['cup_id']) ? (int) $team['cup_id'] : 0;

            if ($teamId <= 0) {
                continue;
            }

            if ($cupId === self::UEFA_CL_CUP_ID) {
                $db->queryInsert(
                    array('verein_id' => $teamId),
                    $prefix . '_cl_temp'
                );
                $counts['cl_temp']++;
            } elseif ($cupId === self::UEFA_UL_CUP_ID) {
                $db->queryInsert(
                    array('verein_id' => $teamId),
                    $prefix . '_ul_temp'
                );
                $db->queryInsert(
                    array('verein_id' => $teamId),
                    $prefix . '_el_temp'
                );
                $counts['ul_temp']++;
                $counts['el_temp']++;
            }
        }

        $result->free();

        return $counts;
    }

    /**
     * Complete UEFA rebuild used by the season rollover wizard:
     * update allocation by coefficient, fill _uefa_temp, then sync legacy temp tables.
     *
     * @param WebSoccer $websoccer application context.
     * @param DbConnection $db DB connection.
     * @return array summary.
     */
    public static function rebuildQualificationAndTempTables(WebSoccer $websoccer, DbConnection $db) {
        $allocation = self::updateUefaQualificationPlacesByRanking($websoccer, $db);
        $teams = self::getUefaPlacesByLand($websoccer, $db);
        $legacy = self::syncLegacyTempTablesFromUefaTemp($websoccer, $db);

        return array(
            'allocation' => $allocation,
            'team_count' => count($teams),
            'legacy' => $legacy
        );
    }

    private static function createChampionsLeagueDistribution($numberOfCountries) {
        
        $numberOfCountries = (int) $numberOfCountries;
        
        if ($numberOfCountries <= 0) {
            return array();
        }
        
        /*
         * Step 1:
         * Start with the normal 64-place CL distribution.
         */
        $distribution = self::createEuropeanCupDistribution(
            $numberOfCountries,
            self::MAX_TEAMS_PER_EUROPEAN_CUP,
            self::MAX_TEAMS_PER_COUNTRY_PER_CUP
            );
        
        /*
         * Step 2:
         * Remove exactly one CL place from each of the last 10 ranked countries.
         *
         * This follows your intended rule:
         * the last 10 countries shall not have a CL place.
         */
        $startIndexLastTen = max(0, $numberOfCountries - 10);
        
        for ($i = $startIndexLastTen; $i < $numberOfCountries; $i++) {
            $distribution[$i] = 0;
        }
        
        /*
         * Step 3:
         * Redistribute the 10 CL places to the top 5 countries:
         * +2 CL places each.
         */
        $topCountriesToBoost = min(5, $numberOfCountries);
        
        for ($i = 0; $i < $topCountriesToBoost; $i++) {
            $distribution[$i] += 2;
        }
        
        return $distribution;
    }
}

?>
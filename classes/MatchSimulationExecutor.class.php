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
 * CM23 Task 1101 | 11.10.2026 | Revision 1 (global simulation lock + atomic match claim)
 *
 * Finds matches to simulate, initializes them and triggers their simulation.
 *
 * @author Ingo Hofmann
 */
class MatchSimulationExecutor {
    
    /**
     * CM23 Task 1101 | 11.10.2026 | Revision 1
     * Nesting depth of the simulation lock within the current request.
     */
    private static $simulationLockDepth = 0;

    /**
     * Acquires the global match simulation lock (MySQL GET_LOCK, non-blocking).
     * Prevents two overlapping requests (e.g. reload_content.php polled every few seconds)
     * from simulating the same match twice. Re-entrant within one request.
     * The lock is released automatically by MySQL if the PHP process dies.
     *
     * @return bool TRUE if the lock is held by this request.
     */
    public static function acquireSimulationLock(WebSoccer $websoccer, DbConnection $db) {
        if (self::$simulationLockDepth > 0) {
            self::$simulationLockDepth++;
            return TRUE;
        }

        $lockName = $db->connection->real_escape_string($websoccer->getConfig('db_prefix') . '_match_simulation');
        $result = $db->executeQuery("SELECT GET_LOCK('" . $lockName . "', 0) AS lock_acquired");
        $row = $result->fetch_assoc();
        $result->free();

        if (!$row || (int) $row['lock_acquired'] !== 1) {
            return FALSE;
        }

        self::$simulationLockDepth = 1;
        return TRUE;
    }

    /**
     * Releases the global match simulation lock acquired by acquireSimulationLock().
     */
    public static function releaseSimulationLock(WebSoccer $websoccer, DbConnection $db) {
        if (self::$simulationLockDepth <= 0) {
            return;
        }

        self::$simulationLockDepth--;
        if (self::$simulationLockDepth > 0) {
            return;
        }

        $lockName = $db->connection->real_escape_string($websoccer->getConfig('db_prefix') . '_match_simulation');
        $result = $db->executeQuery("SELECT RELEASE_LOCK('" . $lockName . "') AS lock_released");
        if ($result instanceof mysqli_result) {
            $result->free();
        }
    }

    /**
     * Gets matches to simulate, registers simulation obervers, creates internal data model (loading data from the database)
     * and eventually calls the Simulator. After simulation, it stores the current state.
     * Additionally, it triggers also youth matches simulation, in case maximum number of matches has not exceeded yet.
     *
     * @param WebSoccer $websoccer request context.
     * @param DbConnection $db database connection.
     */
    public static function simulateOpenMatches(WebSoccer $websoccer, DbConnection $db) {
        if (!self::acquireSimulationLock($websoccer, $db)) {
            echo "Simulation already running in another request - skipped.\n";
            return;
        }

        try {
            self::simulateOpenMatchesWithLock($websoccer, $db);
        } finally {
            self::releaseSimulationLock($websoccer, $db);
        }
    }

    /**
     * Actual simulation run. Must only be called while holding the simulation lock.
     */
    private static function simulateOpenMatchesWithLock(WebSoccer $websoccer, DbConnection $db) {
        $runStart = microtime(TRUE); // CM23 Spielplan: Laufzeitmessung
        
        // correct blocked matches.
        // Safe since Task 1101: this request holds the global simulation lock, so any
        // remaining blocked='1' flag can only be a leftover from an aborted earlier run.
        $db->executeQuery(
            "UPDATE " . $websoccer->getConfig('db_prefix') . "_spiel
                 SET blocked='0'
                 WHERE berechnet='0'"
            );
        
        // count open matches
        $now = $websoccer->getNowAsTimestamp();
        $matchesStr = "SELECT COUNT(*) AS matches
                        FROM ". $websoccer->getConfig('db_prefix') ."_spiel
                        WHERE berechnet != '1' AND datum <= '".$now."' ORDER BY datum, liga_id, id";
        $result = $db->executeQuery($matchesStr);
        $open_matches = $result->fetch_assoc();
        $result->free();

        echo "open m's: ". $open_matches['matches'] ."\n__________________________________\n";
        
        $simulator = new Simulator($db, $websoccer);
        $simulator->setCompletionScope('match'); // CM23 Task 1205: Abschluss nur einmal pro Spiel buchen
        
        // add creating match report texts
        $strategy = $simulator->getSimulationStrategy();
        $simulationObservers = explode(',', $websoccer->getConfig('sim_simulation_observers'));
        foreach ($simulationObservers as $observerClassName) {
            $observerClass = trim($observerClassName);
            if (strlen($observerClass)) {
                $strategy->attachObserver(new $observerClass($websoccer, $db));
            }
        }
        
        $simulatorObservers = explode(',', $websoccer->getConfig('sim_simulator_observers'));
        foreach ($simulatorObservers as $observerClassName) {
            $observerClass = trim($observerClassName);
            if (strlen($observerClass)) {
                $simulator->attachObserver(new $observerClass($websoccer, $db));
            }
        }
        
        // find and execute open matches
        $fromTable = $websoccer->getConfig('db_prefix') .'_spiel AS M';
        $fromTable .= ' INNER JOIN ' . $websoccer->getConfig('db_prefix') .'_verein AS HOME_T ON HOME_T.id = M.home_verein';
        $fromTable .= ' INNER JOIN ' . $websoccer->getConfig('db_prefix') .'_verein AS GUEST_T ON GUEST_T.id = M.gast_verein';
        $fromTable .= ' LEFT JOIN ' . $websoccer->getConfig('db_prefix') .'_aufstellung AS HOME_F ON HOME_F.match_id = M.id AND HOME_F.verein_id = M.home_verein';
        $fromTable .= ' LEFT JOIN ' . $websoccer->getConfig('db_prefix') .'_aufstellung AS GUEST_F ON GUEST_F.match_id = M.id AND GUEST_F.verein_id = M.gast_verein';
        
        $columns['M.id'] = 'match_id';
        $columns['M.spieltyp'] = 'type';
        $columns['M.home_verein'] = 'home_id';
        $columns['M.gast_verein'] = 'guest_id';
        $columns['M.minutes'] = 'minutes';
        $columns['M.regular_end_minute'] = 'regular_end_minute';
        $columns['M.soldout'] = 'soldout';
        $columns['M.elfmeter'] = 'penaltyshooting';
        $columns['M.pokalname'] = 'cup_name';
        $columns['M.pokalrunde'] = 'cup_roundname';
        $columns['M.pokalgruppe'] = 'cup_groupname';
        $columns['M.stadion_id'] = 'custom_stadium_id';
        // Task 1117: eigenes Stadion des Heimvereins, um "fremdes Stadion" korrekt zu erkennen.
        $columns['HOME_T.stadion_id'] = 'home_stadium_id';
        
        $columns['M.player_with_ball'] = 'player_with_ball';
        $columns['M.prev_player_with_ball'] = 'prev_player_with_ball';
        $columns['M.home_tore'] = 'home_goals';
        $columns['M.gast_tore'] = 'guest_goals';
        
        $columns['M.home_offensive'] = 'home_offensive';
        $columns['M.home_setup'] = 'home_setup';
        $columns['M.home_noformation'] = 'home_noformation';
        $columns['M.home_longpasses'] = 'home_longpasses';
        $columns['M.home_counterattacks'] = 'home_counterattacks';
        $columns['M.home_morale'] = 'home_morale';
        $columns['M.home_freekickplayer'] = 'home_freekickplayer';
        $columns['M.home_cornerplayer'] = 'home_cornerplayer';
        $columns['M.gast_offensive'] = 'guest_offensive';
        $columns['M.guest_noformation'] = 'guest_noformation';
        $columns['M.gast_setup'] = 'guest_setup';
        $columns['M.gast_longpasses'] = 'guest_longpasses';
        $columns['M.gast_counterattacks'] = 'guest_counterattacks';
        $columns['M.gast_morale'] = 'guest_morale';
        $columns['M.gast_freekickplayer'] = 'guest_freekickplayer';
        $columns['M.gast_cornerplayer'] = 'guest_cornerplayer';
        
        $columns['HOME_F.id'] = 'home_formation_id';
        $columns['HOME_F.offensive'] = 'home_formation_offensive';
        $columns['HOME_F.setup'] = 'home_formation_setup';
        $columns['HOME_F.longpasses'] = 'home_formation_longpasses';
        $columns['HOME_F.counterattacks'] = 'home_formation_counterattacks';
        $columns['HOME_F.freekickplayer'] = 'home_formation_freekickplayer';
        $columns['HOME_F.cornerplayer'] = 'home_formation_cornerplayer';
        
        $columns['HOME_T.name'] = 'home_name';
        $columns['HOME_T.nationalteam'] = 'home_nationalteam';
        $columns['HOME_T.interimmanager'] = 'home_interimmanager';
        $columns['HOME_T.captain_id'] = 'home_captain_id';
        $columns['GUEST_T.nationalteam'] = 'guest_nationalteam';
        $columns['GUEST_T.name'] = 'guest_name';
        $columns['GUEST_T.captain_id'] = 'guest_captain_id';
        $columns['GUEST_T.interimmanager'] = 'guest_interimmanager';
        
        $columns['HOME_T.user_id'] = 'home_user_id';
        $columns['GUEST_T.user_id'] = 'guest_user_id';
        
        for ($playerNo = 1; $playerNo <= 11; $playerNo++) {
            $columns['HOME_F.spieler' . $playerNo] = 'home_formation_player' . $playerNo;
            $columns['HOME_F.spieler' . $playerNo . '_position'] = 'home_formation_player_pos_' . $playerNo;
            $columns['GUEST_F.spieler' . $playerNo] = 'guest_formation_player' . $playerNo;
            $columns['GUEST_F.spieler' . $playerNo . '_position'] = 'guest_formation_player_pos_' . $playerNo;
            
            if ($playerNo <= 5) {
                $columns['HOME_F.ersatz' . $playerNo] = 'home_formation_bench' . $playerNo;
                $columns['GUEST_F.ersatz' . $playerNo] = 'guest_formation_bench' . $playerNo;
            }
        }
        
        // substitutions
        for ($subNo = 1; $subNo <= 3; $subNo++) {
            // will be used for initial creation
            $columns['HOME_F.w' . $subNo . '_raus'] = 'home_formation_sub' . $subNo . '_out';
            $columns['HOME_F.w' . $subNo . '_rein'] = 'home_formation_sub' . $subNo . '_in';
            $columns['HOME_F.w' . $subNo . '_minute'] = 'home_formation_sub' . $subNo . '_minute';
            $columns['HOME_F.w' . $subNo . '_condition'] = 'home_formation_sub' . $subNo . '_condition';
            $columns['HOME_F.w' . $subNo . '_position'] = 'home_formation_sub' . $subNo . '_position';
            
            // will be used for loading from state
            $columns['M.home_w' . $subNo . '_raus'] = 'home_sub_' . $subNo . '_out';
            $columns['M.home_w' . $subNo . '_rein'] = 'home_sub_' . $subNo . '_in';
            $columns['M.home_w' . $subNo . '_minute'] = 'home_sub_' . $subNo . '_minute';
            $columns['M.home_w' . $subNo . '_condition'] = 'home_sub_' . $subNo . '_condition';
            $columns['M.home_w' . $subNo . '_position'] = 'home_sub_' . $subNo . '_position';
            
            $columns['GUEST_F.w' . $subNo . '_raus'] = 'guest_formation_sub' . $subNo . '_out';
            $columns['GUEST_F.w' . $subNo . '_rein'] = 'guest_formation_sub' . $subNo . '_in';
            $columns['GUEST_F.w' . $subNo . '_minute'] = 'guest_formation_sub' . $subNo . '_minute';
            $columns['GUEST_F.w' . $subNo . '_condition'] = 'guest_formation_sub' . $subNo . '_condition';
            $columns['GUEST_F.w' . $subNo . '_position'] = 'guest_formation_sub' . $subNo . '_position';
            
            $columns['M.gast_w' . $subNo . '_raus'] = 'guest_sub_' . $subNo . '_out';
            $columns['M.gast_w' . $subNo . '_rein'] = 'guest_sub_' . $subNo . '_in';
            $columns['M.gast_w' . $subNo . '_minute'] = 'guest_sub_' . $subNo . '_minute';
            $columns['M.gast_w' . $subNo . '_condition'] = 'guest_sub_' . $subNo . '_condition';
            $columns['M.gast_w' . $subNo . '_position'] = 'guest_sub_' . $subNo . '_position';
        }
        
        $columns['GUEST_F.id'] = 'guest_formation_id';
        $columns['GUEST_F.offensive'] = 'guest_formation_offensive';
        $columns['GUEST_F.setup'] = 'guest_formation_setup';
        $columns['GUEST_F.longpasses'] = 'guest_formation_longpasses';
        $columns['GUEST_F.counterattacks'] = 'guest_formation_counterattacks';
        $columns['GUEST_F.freekickplayer'] = 'guest_formation_freekickplayer';
        $columns['GUEST_F.cornerplayer'] = 'guest_formation_cornerplayer';
        
        $whereCondition = 'M.berechnet != \'1\' AND M.blocked != \'1\' AND M.datum <= %d ORDER BY M.datum ASC, M.liga_id, M.id';
        $parameters = $websoccer->getNowAsTimestamp();
        
        $interval = (int) $websoccer->getConfig('sim_interval');
        
        $maxMatches = (int) $websoccer->getConfig('sim_max_matches_per_run');
        // safety fallback
        if ($maxMatches < 1) {
            $maxMatches = 15;
        }
        
        $result = $db->querySelect($columns, $fromTable, $whereCondition, $parameters, $maxMatches);
        $matchesSimulated = 0;
        $lockArray = array('blocked' => '1');
        $unlockArray = array('blocked' => '0');
        $matchTable = $websoccer->getConfig('db_prefix') . '_spiel';

        while ($matchinfo = $result->fetch_array()) {
            
            // lock record atomically (Task 1101): only continue if this request really claimed the match
            $db->executeQuery(
                "UPDATE " . $matchTable . " SET blocked = '1'"
                . " WHERE id = " . (int) $matchinfo['match_id']
                . " AND blocked = '0' AND berechnet != '1'"
            );
            if ((int) $db->connection->affected_rows !== 1) {
                echo "m_id: " . $matchinfo['match_id'] . " skipped (already locked or simulated)\n";
                continue;
            }
            
            $match = null;

            if ($matchinfo['minutes'] < 1) {
                $match = self::createInitialMatchData($websoccer, $db, $matchinfo);
            } else {
                $match = SimulationStateHelper::loadMatchState($websoccer, $db, $matchinfo);
            }
            
            if ($match != null) {
                if (class_exists('TeamChemistryDataService')) {
                    TeamChemistryDataService::applyRuntimeMatchEffects($websoccer, $db, $match);
                }
                if (class_exists('ManagerCharacterDataService')) {
                    ManagerCharacterDataService::applyMatchEffects($websoccer, $db, $match, FALSE);
                }

                $simulator->simulateMatch($match, $interval);
                SimulationStateHelper::updateState($websoccer, $db, $match);

                /*
                 * IMPORTANT:
                 * Use the simulated score from the $match object.
                 * $matchinfo['home_goals'] and $matchinfo['guest_goals'] are the OLD DB values
                 * from before this simulation run.
                 */
                $homeGoals = (int) $match->homeTeam->getGoals();
                $guestGoals = (int) $match->guestTeam->getGoals();

                // update continental coefficient value only when the match is actually completed
                if ($match->isCompleted && class_exists('ContinentalAssociationDataService')) {
                    
                    $homeCoefficient = 0;
                    $guestCoefficient = 0;
                    
                    $homeTeam = TeamsDataService::getTeamById($websoccer, $db, $matchinfo['home_id']);
                    $guestTeam = TeamsDataService::getTeamById($websoccer, $db, $matchinfo['guest_id']);
                    
                    $homeTeamCountry = $homeTeam['team_country'];
                    $guestTeamCountry = $guestTeam['team_country'];
                    
                    if ($homeGoals > $guestGoals) {
                        $homeCoefficient = 1;
                        $guestCoefficient = 0.5;
                    } else if ($homeGoals < $guestGoals) {
                        $homeCoefficient = 0.5;
                        $guestCoefficient = 1;
                    } else {
                        $homeCoefficient = 0.5;
                        $guestCoefficient = 0.5;
                    }
                    
                    ContinentalAssociationDataService::addCoefficientPointsForCupMatch(
                        $websoccer,
                        $db,
                        $matchinfo['cup_name'],
                        $homeTeamCountry,
                        $guestTeamCountry,
                        $homeCoefficient,
                        $guestCoefficient
                    );
                }
            
                // let garbage collector free memory before script execution by removing all references to objects
                $match->cleanReferences();
                unset($match);
            }
            
            echo "m_id: ". $matchinfo['match_id'] ." min.: ". $matchinfo['minutes']."\n";
            $db->executeQuery("UPDATE ". $websoccer->getConfig('db_prefix') . "_config SET zeitstempel='1' WHERE name='match_simulation'");
            
            // unlock record
            $db->queryUpdate($unlockArray, $matchTable, 'id = %d', $matchinfo['match_id']);
            
            $matchesSimulated++;
        }

        $result->free();
        
        // Simulate youth matches
        $maxYouthMatchesToSimulate = $maxMatches - $matchesSimulated;
        if ($maxYouthMatchesToSimulate) {
            YouthMatchSimulationExecutor::simulateOpenYouthMatches($websoccer, $db, $maxYouthMatchesToSimulate);
        }

        self::writeRuntimeLog($websoccer, (int) $open_matches['matches'], $matchesSimulated, $maxMatches, microtime(TRUE) - $runStart);
    }

    /**
     * CM23 Spielplan: eine CSV-Zeile pro Simulationslauf mit Spielen (offen/simuliert) und Dauer,
     * um die Kapazität (Spiele pro Tag) aus echten Werten zu bestimmen.
     * Datei: generated/sim_runtime_log.csv, ab 5 MB wird sie einmal nach .old verschoben.
     * Abschalten mit der Einstellung sim_runtime_log = 0. Fehler beim Schreiben stoppen die Simulation nicht.
     */
    private static function writeRuntimeLog(WebSoccer $websoccer, $openMatches, $simulatedMatches, $maxMatches, $seconds) {
        try {
            try {
                $enabled = $websoccer->getConfig('sim_runtime_log');
            } catch (Exception $e) {
                $enabled = '1';
            }
            if ($enabled === '0' || $enabled === 0 || $simulatedMatches < 1 || !defined('BASE_FOLDER')) {
                return;
            }
            $file = BASE_FOLDER . '/generated/sim_runtime_log.csv';
            if (file_exists($file) && filesize($file) > 5 * 1024 * 1024) {
                @rename($file, $file . '.old');
            }
            $isNew = !file_exists($file);
            $line = ($isNew ? "datum;offen;simuliert;max_pro_lauf;sekunden\n" : '')
                . date('Y-m-d H:i:s', $websoccer->getNowAsTimestamp()) . ';' . (int) $openMatches . ';' . (int) $simulatedMatches
                . ';' . (int) $maxMatches . ';' . number_format((float) $seconds, 2, '.', '') . "\n";
            if (@file_put_contents($file, $line, FILE_APPEND | LOCK_EX) === FALSE) {
                error_log(date('Y-m-d H:i:s') . ' | WARNING | MatchSimulationExecutor | runtime log not writable: ' . $file);
            }
        } catch (Exception $e) {
            error_log(date('Y-m-d H:i:s') . ' | WARNING | MatchSimulationExecutor | runtime log failed: ' . $e->getMessage());
        }
    }
    
    public static function handleBothTeamsHaveNoFormation(WebSoccer $websoccer, DbConnection $db, $homeTeam, $guestTeam, SimulationMatch $match) {
        $homeTeam->noFormationSet = TRUE;
        $guestTeam->noFormationSet = TRUE;
        
        if ($websoccer->getConfig('sim_noformation_bothteams') == 'computer') {
            SimulationFormationHelper::generateNewFormationForTeam($websoccer, $db, $homeTeam, $match->id);
            SimulationFormationHelper::generateNewFormationForTeam($websoccer, $db, $guestTeam, $match->id);
        } else {
            $match->isCompleted = TRUE;
        }
    }
    
    public static function handleOneTeamHasNoFormation(WebSoccer $websoccer, DbConnection $db, $team, SimulationMatch $match) {
        $team->noFormationSet = TRUE;
        
        if ($websoccer->getConfig('sim_createformation_without_manager') && self::teamHasNoManager($websoccer, $db, $team->id)) {
            SimulationFormationHelper::generateNewFormationForTeam($websoccer, $db, $team, $match->id);
        } else {
            if ($websoccer->getConfig('sim_noformation_oneteam') == '0_0') {
                $match->isCompleted = TRUE;
            } else if ($websoccer->getConfig('sim_noformation_oneteam') == '3_0') {
                $opponentTeam = ($match->homeTeam->id == $team->id) ? $match->guestTeam : $match->homeTeam;
                $opponentTeam->setGoals(3);
                $match->isCompleted = TRUE;
            } else {
                SimulationFormationHelper::generateNewFormationForTeam($websoccer, $db, $team, $match->id);
            }
        }
    }
    
    public static function createInitialMatchData(WebSoccer $websoccer, DbConnection $db, $matchinfo) {
        
        // delete any match report items, in case a previous initial simulation failed in between.
        $db->queryDelete($websoccer->getConfig('db_prefix') . '_spiel_berechnung', 'spiel_id = %d', $matchinfo['match_id']);
        $db->queryDelete($websoccer->getConfig('db_prefix') . '_matchreport', 'match_id = %d', $matchinfo['match_id']);
        
        // create model
        $homeOffensive = ($matchinfo['home_formation_offensive'] > 0) ? $matchinfo['home_formation_offensive'] : $websoccer->getConfig('sim_createformation_without_manager_offensive');
        $guestOffensive = ($matchinfo['guest_formation_offensive'] > 0) ? $matchinfo['guest_formation_offensive'] : $websoccer->getConfig('sim_createformation_without_manager_offensive');
        
        $homeTeam = new SimulationTeam($matchinfo['home_id'], $homeOffensive);
        $homeTeam->setup = $matchinfo['home_formation_setup'];
        $homeTeam->isNationalTeam = $matchinfo['home_nationalteam'];
        $homeTeam->isManagedByInterimManager = $matchinfo['home_interimmanager'];
        $homeTeam->name = $matchinfo['home_name'];
        $homeTeam->longPasses = $matchinfo['home_formation_longpasses'];
        $homeTeam->counterattacks = $matchinfo['home_formation_counterattacks'];
        
        $guestTeam = new SimulationTeam($matchinfo['guest_id'], $guestOffensive);
        $guestTeam->setup = $matchinfo['guest_formation_setup'];
        $guestTeam->isNationalTeam = $matchinfo['guest_nationalteam'];
        $guestTeam->isManagedByInterimManager = $matchinfo['guest_interimmanager'];
        $guestTeam->name = $matchinfo['guest_name'];
        $guestTeam->longPasses = $matchinfo['guest_formation_longpasses'];
        $guestTeam->counterattacks = $matchinfo['guest_formation_counterattacks'];
        
        $match = new SimulationMatch($matchinfo['match_id'], $homeTeam, $guestTeam, 0);
        $match->regularEndMinute = 90 + SimulationHelper::getMagicNumber(1, 5);
        $match->type = $matchinfo['type'];
        $match->penaltyShootingEnabled = $matchinfo['penaltyshooting'];
        $match->cupName = $matchinfo['cup_name'];
        $match->cupRoundName = $matchinfo['cup_roundname'];
        $match->cupRoundGroup = $matchinfo['cup_groupname'];
        $match->isAtForeignStadium = self::isForeignStadium($matchinfo);
        $match->isBigGame = PlayerPersonalityDataService::isBigGameMatch($websoccer, $db, $match);
        
        if (!$matchinfo['home_formation_id'] && !$matchinfo['guest_formation_id']) {
            self::handleBothTeamsHaveNoFormation($websoccer, $db, $homeTeam, $guestTeam, $match);
        } else if (!$matchinfo['home_formation_id']) {
            self::handleOneTeamHasNoFormation($websoccer, $db, $homeTeam, $match);
            
            self::addPlayers($websoccer, $db, $match->guestTeam, $matchinfo, 'guest');
            self::addSubstitution($websoccer, $db, $match->guestTeam, $matchinfo, 'guest');
        } else if (!$matchinfo['guest_formation_id']) {
            self::handleOneTeamHasNoFormation($websoccer, $db, $guestTeam, $match);
            
            self::addPlayers($websoccer, $db, $match->homeTeam, $matchinfo, 'home');
            self::addSubstitution($websoccer, $db, $match->homeTeam, $matchinfo, 'home');
        } else {
            self::addPlayers($websoccer, $db, $match->homeTeam, $matchinfo, 'home');
            self::addPlayers($websoccer, $db, $match->guestTeam, $matchinfo, 'guest');
            
            self::addSubstitution($websoccer, $db, $match->homeTeam, $matchinfo, 'home');
            self::addSubstitution($websoccer, $db, $match->guestTeam, $matchinfo, 'guest');
        }

        // Derby/rivalry matches create extra tension before kickoff.
        RivalriesDataService::applyPreMatchMoraleBonus($websoccer, $db, $match);

        // Team chemistry gives only a small extra morale/runtime effect before kickoff.
        if (class_exists('TeamChemistryDataService')) {
            TeamChemistryDataService::applyInitialMatchEffects($websoccer, $db, $match);
        }

        // Tactical style identity adds a deliberately small runtime effect.
        if (class_exists('TacticalStyleDataService')) {
            TacticalStyleDataService::applyMatchEffects($websoccer, $db, $match);
        }

        // Manager character adds small situational leadership effects.
        if (class_exists('ManagerCharacterDataService')) {
            ManagerCharacterDataService::applyMatchEffects($websoccer, $db, $match, TRUE);
        }
        
        return $match;
    }
    
    public static function addPlayers(WebSoccer $websoccer, DbConnection $db, SimulationTeam $team, $matchinfo, $columnPrefix) {
        
        $fromTable = $websoccer->getConfig('db_prefix') . '_spieler';
        
        $columns['verein_id'] = 'team_id';
        $columns['nation'] = 'nation';
        $columns['position'] = 'position';
        $columns['position_main'] = 'mainPosition';
        $columns['position_second'] = 'secondPosition';
        $columns['vorname'] = 'firstName';
        $columns['nachname'] = 'lastName';
        $columns['kunstname'] = 'pseudonym';
        $columns['w_staerke'] = 'strength';
        $columns['w_technik'] = 'technique';
        $columns['w_kondition'] = 'stamina';
        $columns['w_frische'] = 'freshness';
        $columns['w_zufriedenheit'] = 'satisfaction';
        $columns['w_talent'] = 'talent';
        $columns['personality'] = 'personality';
        
        $columns['w_passing'] = 'strength_passing';
        $columns['w_shooting'] = 'strength_shooting';
        $columns['w_tackling'] = 'strength_tackling';
        $columns['w_heading'] = 'strength_heading';
        $columns['w_pace'] = 'strength_pace';
        $columns['w_freekick'] = 'strength_freekick';
        $columns['w_creativity'] = 'strength_creativity';
        $columns['w_influence'] = 'strength_influence';
        $columns['w_flair'] = 'strength_flair';
        $columns['w_penalty'] = 'strength_penalty';
        $columns['w_penalty_killing'] = 'strength_penalty_killing';
        
        $columns['st_spiele'] = 'matches_played';
        
        if ($websoccer->getConfig('players_aging') == 'birthday') {
            $ageColumn = 'TIMESTAMPDIFF(YEAR,geburtstag,CURDATE())';
        } else {
            $ageColumn = 'age';
        }

        $columns[$ageColumn] = 'age';
        
        $whereCondition = 'id = %d AND verletzt = 0';
        if (!$team->isNationalTeam && class_exists('MedicalCenterDataService')) {
            MedicalCenterDataService::ensureSchema($websoccer, $db);
            $whereCondition = 'id = %d AND (verletzt = 0 OR (verletzt = 1 AND id IN (SELECT player_id FROM ' . $websoccer->getConfig('db_prefix') . "_injury_clearance WHERE match_id = " . (int) $matchinfo['match_id'] . " AND status = 'open')))";
        }
        
        // player must not be blocked
        if ($team->isNationalTeam) {
            $whereCondition .= ' AND gesperrt_nationalteam = 0';
        } elseif ($matchinfo['type'] == 'Pokalspiel') {
            $whereCondition .= ' AND gesperrt_cups = 0';
        } elseif ($matchinfo['type'] != 'Freundschaft') {
            $whereCondition .= ' AND gesperrt = 0';
        }
        
        $positionMapping = SimulationHelper::getPositionsMapping();
        
        $addedPlayers = 0;

        for ($playerNo = 1; $playerNo <= 11; $playerNo++) {
            $playerId = $matchinfo[$columnPrefix . '_formation_player' . $playerNo];
            $mainPosition =  $matchinfo[$columnPrefix . '_formation_player_pos_' . $playerNo];
            
            $result = $db->querySelect($columns, $fromTable, $whereCondition, $playerId);
            $playerinfo = $result->fetch_array();
            $result->free();
            
            // is player still in team?
            if (
                (isset($playerinfo['team_id']) && $playerinfo['team_id'] == $team->id)
                || ($team->isNationalTeam && isset($playerinfo['nation']) && $playerinfo['nation'] == $team->name)
            ) {
                $position = $positionMapping[$mainPosition];
                
                // add strength if player has no user
                $playerTeam = TeamsDataService::getTeamById($websoccer, $db, $playerinfo['team_id']);
                if ($playerTeam['team_user_id'] <= 0) {
                    $computerFactor = $this->_websoccer->getConfig('computor_simulation_factor');
                } else {
                    $computerFactor = 1;
                }
                
                echo "ComputerFactor: ". $computerFactor ." userId: ". $playerinfo['team_id'] ."<br>\n";
                
                // add strength if team is 'superclub'
                if ($playerTeam['team_superclub'] == '1') {
                    $superTeamFactor = $this->_websoccer->getConfig('superclub_simulation_factor');
                } else {
                    $superTeamFactor = 1;
                }
                
                echo "superTeamFactor: ". $superTeamFactor ."<br>\n";
                
                // Stärke = Stärke x (Talent/5) * computerFactor;
                $strength = ($playerinfo['strength'] * ($playerinfo['talent'] / 5)) * $computerFactor * $superTeamFactor;
                
                // player becomes weaker: wrong position
                if (
                    $playerinfo['position'] != $position
                    && $playerinfo['mainPosition'] != $mainPosition
                    && $playerinfo['secondPosition'] != $mainPosition
                ) {
                    $strength = round($strength * (1 - $websoccer->getConfig('sim_strength_reduction_wrongposition') / 100));
                    
                // player becomes weaker: secondary position
                } elseif (
                    strlen($playerinfo['mainPosition'])
                    && $playerinfo['mainPosition'] != $mainPosition
                    && ($playerinfo['position'] == $position || $playerinfo['secondPosition'] == $mainPosition)
                ) {
                    $strength = round($strength * (1 - $websoccer->getConfig('sim_strength_reduction_secondary') / 100));
                }
                    
                $player = new SimulationPlayer(
                    $playerId,
                    $team,
                    $position,
                    $mainPosition,
                    3.0,
                    $playerinfo['age'],
                    $strength,
                    $playerinfo['technique'],
                    $playerinfo['stamina'],
                    $playerinfo['freshness'],
                    $playerinfo['satisfaction'],
                    $playerinfo['strength_passing'],
                    $playerinfo['strength_shooting'],
                    $playerinfo['strength_tackling'],
                    $playerinfo['strength_heading'],
                    $playerinfo['strength_influence'],
                    $playerinfo['strength_creativity'],
                    $playerinfo['strength_flair'],
                    $playerinfo['strength_pace'],
                    $playerinfo['strength_freekick'],
                    $playerinfo['strength_penalty'],
                    $playerinfo['strength_penalty_killing'],
                    $playerinfo['personality']
                );
                if (class_exists('PlayerTraitsDataService')) {
                    PlayerTraitsDataService::applyTraitsToSimulationPlayer($websoccer, $db, $player);
                }
                    
                if (strlen($playerinfo['pseudonym'])) {
                    $player->name = $playerinfo['pseudonym'];
                } else {
                    $player->name = $playerinfo['firstName'] . ' ' . $playerinfo['lastName'];
                }
                
                $team->positionsAndPlayers[$player->position][] = $player;
                
                SimulationStateHelper::createSimulationRecord($websoccer, $db, $matchinfo['match_id'], $player);
                
                $addedPlayers++;
                
                // is player the team captain?
                if ($matchinfo[$columnPrefix . '_captain_id'] == $playerId) {
                    self::computeMorale($player, $playerinfo['matches_played']);
                }
                
                // is player free kick or corner taker?
                if ($matchinfo[$columnPrefix . '_formation_freekickplayer'] == $playerId) {
                    $team->freeKickPlayer = $player;
                }
                if ($matchinfo[$columnPrefix . '_formation_cornerplayer'] == $playerId) {
                    $team->cornerPlayer = $player;
                }
            }
        }
        
        // generate new formation if formation is invalid
        if (
            $addedPlayers < 11
            && $websoccer->getConfig('sim_createformation_on_invalidsubmission')
        ) {
            // delete existing invalid formation
            $db->queryDelete($websoccer->getConfig('db_prefix') . '_spiel_berechnung', 'spiel_id = %d AND team_id = %d', array($matchinfo['match_id'], $team->id));
            $team->positionsAndPlayers = array();
            
            // generate a new one
            SimulationFormationHelper::generateNewFormationForTeam($websoccer, $db, $team, $matchinfo['match_id']);
            $team->noFormationSet = TRUE;
            return;
        }
            
        // bench
        for ($playerNo = 1; $playerNo <= 5; $playerNo++) {
            $playerId = $matchinfo[$columnPrefix . '_formation_bench' . $playerNo];
            
            $result = $db->querySelect($columns, $fromTable, $whereCondition, $playerId);
            $playerinfo = $result->fetch_array();
            $result->free();
            
            // is player still in team?
            if (
                (isset($playerinfo['team_id']) && $playerinfo['team_id'] == $team->id)
                || ($team->isNationalTeam && isset($playerinfo['nation']) && $playerinfo['nation'] == $team->name)
            ) {
                $player = new SimulationPlayer(
                    $playerId,
                    $team,
                    $playerinfo['position'],
                    $playerinfo['mainPosition'],
                    3.0,
                    $playerinfo['age'],
                    $playerinfo['strength'],
                    $playerinfo['technique'],
                    $playerinfo['stamina'],
                    $playerinfo['freshness'],
                    $playerinfo['satisfaction'],
                    $playerinfo['strength_passing'],
                    $playerinfo['strength_shooting'],
                    $playerinfo['strength_tackling'],
                    $playerinfo['strength_heading'],
                    $playerinfo['strength_influence'],
                    $playerinfo['strength_creativity'],
                    $playerinfo['strength_flair'],
                    $playerinfo['strength_pace'],
                    $playerinfo['strength_freekick'],
                    $playerinfo['strength_penalty'],
                    $playerinfo['strength_penalty_killing'],
                    $playerinfo['personality']
                );
                if (class_exists('PlayerTraitsDataService')) {
                    PlayerTraitsDataService::applyTraitsToSimulationPlayer($websoccer, $db, $player);
                }
                
                if (strlen($playerinfo['pseudonym'])) {
                    $player->name = $playerinfo['pseudonym'];
                } else {
                    $player->name = $playerinfo['firstName'] . ' ' . $playerinfo['lastName'];
                }
                
                $team->playersOnBench[$playerId] = $player;
                
                SimulationStateHelper::createSimulationRecord($websoccer, $db, $matchinfo['match_id'], $player, TRUE);
            }
        }
    }
    
    public static function addSubstitution(WebSoccer $websoccer, DbConnection $db, SimulationTeam $team, $matchinfo, $columnPrefix) {
        
        for ($subNo = 1; $subNo <= 3; $subNo++) {
            if ($matchinfo[$columnPrefix . '_formation_sub' . $subNo . '_out']) {
                $out = $matchinfo[$columnPrefix . '_formation_sub' . $subNo . '_out'];
                $in = $matchinfo[$columnPrefix . '_formation_sub' . $subNo . '_in'];
                $minute = $matchinfo[$columnPrefix . '_formation_sub' . $subNo . '_minute'];
                $condition = $matchinfo[$columnPrefix . '_formation_sub' . $subNo . '_condition'];
                $position = $matchinfo[$columnPrefix . '_formation_sub' . $subNo . '_position'];
                
                if (isset($team->playersOnBench[$in])) {
                    $playerIn = $team->playersOnBench[$in];
                    
                    $playerOut = self::findPlayerOnField($team, $out);
                    
                    if ($playerIn && $playerOut) {
                        $sub = new SimulationSubstitution($minute, $playerIn, $playerOut, $condition, $position);
                        $team->substitutions[] = $sub;
                    }
                }
            }
        }
    }
    
    public static function findPlayerOnField(SimulationTeam $team, $playerId) {
        foreach ($team->positionsAndPlayers as $position => $players) {
            foreach ($players as $player) {
                if ($player->id == $playerId) {
                    return $player;
                }
            }
        }
        
        return false;
    }
    
    public static function teamHasNoManager(WebSoccer $websoccer, DbConnection $db, $teamId) {
        // query user id
        $columns = 'user_id';
        $fromTable = $websoccer->getConfig('db_prefix') . '_verein';
        $whereCondition = 'id = %d';
        $parameters = $teamId;
        
        $result = $db->querySelect($columns, $fromTable, $whereCondition, $parameters);
        $teaminfo = $result->fetch_array();
        $result->free();
        
        return !(isset($teaminfo['user_id']) && $teaminfo['user_id']);
    }
    
    public static function computeMorale(SimulationPlayer $captain, $matchesPlayed) {
        // morale is at the moment completely dependend on team captain
        $morale = 0;
        
        // consider age: Every year gives 5%. Example: a 30 years old player brings 70%.
        $morale += ($captain->age - 16) * 5;
        
        // consider number of played matches. Bonus of up to 40%, if player had 100+ matches.
        $morale += min(40, round($matchesPlayed / 2));
        
        // consider influence & flair of captain
        $influence = $captain->strengthInfluence / 100;
        $flair = $captain->strengthFlair / 100;
        
        // consider strength. Weak teams will be too strong otherwise.
        $morale = $morale * (($captain->strength + $influence + $flair) / 300);
        
        $morale = $morale * PlayerPersonalityDataService::getCaptainMoraleMultiplier($captain->personality);
        $morale = min(100, max(0, $morale));
        $captain->team->morale = $morale;
    }
    

    /**
     * Task 1117: Pokal-/Europapokalspiele werden mit stadion_id = Heimstadion angelegt.
     * Nur ein Stadion, das NICHT das eigene Heimstadion ist, gilt als fremd (neutral).
     */
    public static function isForeignStadium($matchinfo) {
        $customStadiumId = (isset($matchinfo['custom_stadium_id'])) ? (int) $matchinfo['custom_stadium_id'] : 0;
        if ($customStadiumId <= 0) {
            return FALSE;
        }

        $homeStadiumId = (isset($matchinfo['home_stadium_id'])) ? (int) $matchinfo['home_stadium_id'] : 0;
        return ($homeStadiumId <= 0 || $customStadiumId !== $homeStadiumId);
    }
}

?>
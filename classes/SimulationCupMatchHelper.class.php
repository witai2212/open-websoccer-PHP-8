<?php
/******************************************************

  This file is part of OpenWebSoccer-Sim.
  CM23 Task 1002 | 24.08.2026 | Revision 1
  CM23 Task 1007 | 25.08.2026 | Revision 2
  CM23 Task 1103 | 11.10.2026 | Revision 3 (idempotent cup progression)
  CM23 Task 1104 | 11.10.2026 | Revision 4 (safe knock-out pairing)
  CM23 Task 1105 | 11.10.2026 | Revision 5 (idempotent group stage -> knock-out transition)
  CM23 Task 1108 | 11.10.2026 | Revision 6 (knock-out decision reusable for admin "complete match")

******************************************************/

/**
 * Helps considering whether a cup match needs to be extended
 * and helps generating matches.
 *
 * @author Ingo Hofmann
 */
class SimulationCupMatchHelper {

    /**
     * CM23 Task 1103: cached result of the cup_progress_log table check (per request).
     * NULL = not checked yet.
     */
    private static $progressLogAvailable = NULL;

    /**
     * CM23 Task 1104: TRUE while createNextRoundMatchAndPayAwards() holds an open transaction,
     * so nested helpers do not start (and implicitly commit) a second one.
     */
    private static $inCupTransaction = FALSE;

    /**
     * Checks if the specified cup match requires extra time / penalties.
     * It also creates the following round as soon as a winner is known.
     *
     * CM23 Task 1108: decision logic moved to determineKnockoutResult() (unchanged behaviour).
     */
    public static function checkIfExtensionIsRequired(WebSoccer $websoccer, DbConnection $db, SimulationMatch $match) {

        if (strlen($match->cupRoundGroup)) {
            return FALSE;
        }

        $result = self::determineKnockoutResult(
            $websoccer,
            $db,
            $match->homeTeam->id,
            $match->guestTeam->id,
            $match->homeTeam->getGoals(),
            $match->guestTeam->getGoals(),
            $match->cupName,
            $match->cupRoundName
        );

        if ($result['status'] === 'undecided') {
            return TRUE;
        }

        if ($result['status'] === 'decided') {
            self::createNextRoundMatchAndPayAwards(
                $websoccer,
                $db,
                $result['winner'],
                $result['loser'],
                $match->cupName,
                $match->cupRoundName,
                $match->id
            );
        }

        return FALSE;
    }

    /**
     * CM23 Task 1108: decides a knock-out cup match (single match or second leg).
     * Writes nothing.
     *
     * @return array 'status' => 'decided' (with 'winner' and 'loser'),
     *               'undecided' (draw / level on aggregate and away goals: extra time, penalties or admin decision needed),
     *               'first_leg' (other leg not played yet: no decision now).
     */
    public static function determineKnockoutResult(
        WebSoccer $websoccer,
        DbConnection $db,
        $homeTeamId,
        $guestTeamId,
        $homeGoals,
        $guestGoals,
        $cupName,
        $cupRoundName
    ) {
        $homeGoals = (int) $homeGoals;
        $guestGoals = (int) $guestGoals;

        $columns['home_tore'] = 'home_goals';
        $columns['gast_tore'] = 'guest_goals';
        $columns['berechnet'] = 'is_simulated';

        $whereCondition = 'home_verein = %d AND gast_verein = %d AND pokalname = \'%s\' AND pokalrunde = \'%s\'';
        $result = $db->querySelect(
            $columns,
            $websoccer->getConfig('db_prefix') . '_spiel',
            $whereCondition,
            array($guestTeamId, $homeTeamId, $cupName, $cupRoundName),
            1
        );
        $otherRound = $result->fetch_array();
        $result->free();

        if (!$otherRound) {
            if ($homeGoals == $guestGoals) {
                return array('status' => 'undecided');
            } elseif ($homeGoals > $guestGoals) {
                return array('status' => 'decided', 'winner' => $homeTeamId, 'loser' => $guestTeamId);
            }
            return array('status' => 'decided', 'winner' => $guestTeamId, 'loser' => $homeTeamId);
        }

        if (isset($otherRound['is_simulated']) && !$otherRound['is_simulated']) {
            return array('status' => 'first_leg');
        }

        $totalHomeGoals = $homeGoals + $otherRound['guest_goals'];
        $totalGuestGoals = $guestGoals + $otherRound['home_goals'];

        if ($totalHomeGoals > $totalGuestGoals) {
            return array('status' => 'decided', 'winner' => $homeTeamId, 'loser' => $guestTeamId);
        } elseif ($totalHomeGoals < $totalGuestGoals) {
            return array('status' => 'decided', 'winner' => $guestTeamId, 'loser' => $homeTeamId);
        }

        $homeTeamAwayGoals = $otherRound['guest_goals'];
        $guestTeamAwayGoals = $guestGoals;

        if ($homeTeamAwayGoals > $guestTeamAwayGoals) {
            return array('status' => 'decided', 'winner' => $homeTeamId, 'loser' => $guestTeamId);
        } elseif ($homeTeamAwayGoals < $guestTeamAwayGoals) {
            return array('status' => 'decided', 'winner' => $guestTeamId, 'loser' => $homeTeamId);
        }

        return array('status' => 'undecided');
    }

    /**
     * Pays configured cup round awards and creates the next round.
     *
     * CM23 Task 1103: runs at most once per decided tie. Before anything is paid or created,
     * the decision is claimed in <prefix>_cup_progress_log (unique per match, per round winner
     * and per round loser). Claim, awards, achievements and next-round match are written in
     * one transaction: either all of it happens or nothing.
     *
     * @param int $matchId ID of the match that decided the tie (second leg for two-legged ties).
     */
    public static function createNextRoundMatchAndPayAwards(
        WebSoccer $websoccer,
        DbConnection $db,
        $winnerTeamId,
        $loserTeamId,
        $cupName,
        $cupRound,
        $matchId = 0
    ) {
        $round = self::loadCupRoundForProgress($websoccer, $db, $cupName, $cupRound);
        if (!$round) {
            return;
        }

        if (!self::isProgressLogAvailable($websoccer, $db)) {
            // fallback: table missing and could not be created -> old behaviour (not idempotent)
            error_log('CM23 Task 1103: cup_progress_log not available, cup progression is NOT protected against duplicates.');
            self::applyCupProgress($websoccer, $db, $round, $winnerTeamId, $loserTeamId, $cupName);
            return;
        }

        $db->connection->begin_transaction();
        self::$inCupTransaction = TRUE;
        try {
            if (!self::claimCupProgress($websoccer, $db, $matchId, $round['round_id'], $winnerTeamId, $loserTeamId)) {
                $db->connection->rollback();
                error_log('CM23 Task 1103: cup progression skipped (already done) - match ' . (int) $matchId
                    . ', round ' . (int) $round['round_id'] . ', winner ' . (int) $winnerTeamId . ', loser ' . (int) $loserTeamId);
                return;
            }

            self::applyCupProgress($websoccer, $db, $round, $winnerTeamId, $loserTeamId, $cupName);

            $db->connection->commit();
        } catch (Exception $e) {
            $db->connection->rollback();
            throw $e;
        } finally {
            self::$inCupTransaction = FALSE;
        }
    }

    /**
     * CM23 Task 1103: loads cup and round data needed for the progression.
     *
     * @return array|null
     */
    private static function loadCupRoundForProgress(WebSoccer $websoccer, DbConnection $db, $cupName, $cupRound) {
        $columns['C.id'] = 'cup_id';
        $columns['C.winner_award'] = 'cup_winner_award';
        $columns['C.second_award'] = 'cup_second_award';
        $columns['C.perround_award'] = 'cup_perround_award';
        $columns['R.id'] = 'round_id';
        $columns['R.finalround'] = 'is_finalround';

        $fromTable = $websoccer->getConfig('db_prefix') . '_cup_round AS R';
        $fromTable .= ' INNER JOIN ' . $websoccer->getConfig('db_prefix') . '_cup AS C ON C.id = R.cup_id';

        $result = $db->querySelect(
            $columns,
            $fromTable,
            'C.name = \'%s\' AND R.name = \'%s\'',
            array($cupName, $cupRound),
            1
        );
        $round = $result->fetch_array();
        $result->free();

        return $round ? $round : NULL;
    }

    /**
     * CM23 Task 1103: checks once per request whether <prefix>_cup_progress_log exists
     * and creates it if missing.
     */
    private static function isProgressLogAvailable(WebSoccer $websoccer, DbConnection $db) {
        if (self::$progressLogAvailable !== NULL) {
            return self::$progressLogAvailable;
        }

        $table = $websoccer->getConfig('db_prefix') . '_cup_progress_log';

        try {
            $result = $db->executeQuery("SHOW TABLES LIKE '" . $db->connection->real_escape_string($table) . "'");
            $exists = ($result->num_rows > 0);
            $result->free();

            if (!$exists) {
                $db->executeQuery(self::getProgressLogDdl($table));
            }

            self::$progressLogAvailable = TRUE;
        } catch (Exception $e) {
            error_log('CM23 Task 1103: could not create ' . $table . ': ' . $e->getMessage());
            self::$progressLogAvailable = FALSE;
        }

        return self::$progressLogAvailable;
    }

    /**
     * CM23 Task 1103: DDL of the progression log (same as _review/task1103/cup_progress_log.sql).
     */
    private static function getProgressLogDdl($table) {
        return "CREATE TABLE IF NOT EXISTS " . $table . " (
            id INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            match_id INT(10) DEFAULT NULL,
            cup_round_id INT(10) NOT NULL,
            winner_team_id INT(10) NOT NULL,
            loser_team_id INT(10) NOT NULL,
            created_at INT(10) NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_cup_progress_match (match_id),
            UNIQUE KEY uq_cup_progress_round_winner (cup_round_id, winner_team_id),
            UNIQUE KEY uq_cup_progress_round_loser (cup_round_id, loser_team_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3";
    }

    /**
     * CM23 Task 1103: claims the progression of one tie.
     *
     * @return bool TRUE if this call claimed it, FALSE if it was already done before
     *              (same match, or the same team already won / lost this round).
     */
    private static function claimCupProgress(
        WebSoccer $websoccer,
        DbConnection $db,
        $matchId,
        $roundId,
        $winnerTeamId,
        $loserTeamId
    ) {
        $matchIdSql = ((int) $matchId > 0) ? (string) (int) $matchId : 'NULL';

        try {
            $db->executeQuery(
                'INSERT INTO ' . $websoccer->getConfig('db_prefix') . '_cup_progress_log'
                . ' (match_id, cup_round_id, winner_team_id, loser_team_id, created_at) VALUES ('
                . $matchIdSql . ', '
                . (int) $roundId . ', '
                . (int) $winnerTeamId . ', '
                . (int) $loserTeamId . ', '
                . (int) $websoccer->getNowAsTimestamp() . ')'
            );
        } catch (Exception $e) {
            if ((int) $db->connection->errno === 1062) {
                return FALSE;
            }
            throw $e;
        }

        return TRUE;
    }

    /**
     * Pays awards, writes achievements and creates the following match(es).
     * Unchanged logic from before Task 1103 - must only be called after claimCupProgress().
     */
    private static function applyCupProgress(
        WebSoccer $websoccer,
        DbConnection $db,
        array $round,
        $winnerTeamId,
        $loserTeamId,
        $cupName
    ) {
        if ($round['cup_perround_award']) {
            BankAccountDataService::creditAmount(
                $websoccer,
                $db,
                $winnerTeamId,
                $round['cup_perround_award'],
                'cup_cuproundaward_perround_subject',
                $cupName
            );
            BankAccountDataService::creditAmount(
                $websoccer,
                $db,
                $loserTeamId,
                $round['cup_perround_award'],
                'cup_cuproundaward_perround_subject',
                $cupName
            );
        }

        $result = $db->querySelect(
            'user_id',
            $websoccer->getConfig('db_prefix') . '_verein',
            'id = %d',
            $winnerTeamId
        );
        $winnerclub = $result->fetch_array();
        $result->free();

        $result = $db->querySelect(
            'user_id',
            $websoccer->getConfig('db_prefix') . '_verein',
            'id = %d',
            $loserTeamId
        );
        $loserclub = $result->fetch_array();
        $result->free();

        $now = $websoccer->getNowAsTimestamp();

        if (!empty($winnerclub['user_id'])) {
            $db->queryInsert(
                array(
                    'user_id' => $winnerclub['user_id'],
                    'team_id' => $winnerTeamId,
                    'cup_round_id' => $round['round_id'],
                    'date_recorded' => $now
                ),
                $websoccer->getConfig('db_prefix') . '_achievement',
                TRUE // UNIQUE(team_id, cup_round_id): doppelte Eintraege werden ignoriert
            );
        }

        if (!empty($loserclub['user_id'])) {
            $db->queryInsert(
                array(
                    'user_id' => $loserclub['user_id'],
                    'team_id' => $loserTeamId,
                    'cup_round_id' => $round['round_id'],
                    'date_recorded' => $now
                ),
                $websoccer->getConfig('db_prefix') . '_achievement',
                TRUE // UNIQUE(team_id, cup_round_id): doppelte Eintraege werden ignoriert
            );
        }

        if ($round['is_finalround']) {
            if ($round['cup_winner_award']) {
                BankAccountDataService::creditAmount(
                    $websoccer,
                    $db,
                    $winnerTeamId,
                    $round['cup_winner_award'],
                    'cup_cuproundaward_winner_subject',
                    $cupName
                );
            }
            if ($round['cup_second_award']) {
                BankAccountDataService::creditAmount(
                    $websoccer,
                    $db,
                    $loserTeamId,
                    $round['cup_second_award'],
                    'cup_cuproundaward_second_subject',
                    $cupName
                );
            }

            $db->queryUpdate(
                array('winner_id' => $winnerTeamId),
                $websoccer->getConfig('db_prefix') . '_cup',
                'id = %d',
                $round['cup_id']
            );

            if (!empty($winnerclub['user_id'])) {
                BadgesDataService::awardBadgeIfApplicable(
                    $websoccer,
                    $db,
                    $winnerclub['user_id'],
                    'cupwinner'
                );
            }

            return;
        }

        $columns = 'id,firstround_date,secondround_date,name';
        $fromTable = $websoccer->getConfig('db_prefix') . '_cup_round';

        $result = $db->querySelect(
            $columns,
            $fromTable,
            'from_winners_round_id = %d',
            $round['round_id'],
            1
        );
        $winnerRound = $result->fetch_array();
        $result->free();

        if (isset($winnerRound['id'])) {
            self::createMatchForTeamAndRound(
                $websoccer,
                $db,
                $winnerTeamId,
                $winnerRound['id'],
                $winnerRound['firstround_date'],
                $winnerRound['secondround_date'],
                $cupName,
                $winnerRound['name']
            );
        }

        $result = $db->querySelect(
            $columns,
            $fromTable,
            'from_loosers_round_id = %d',
            $round['round_id'],
            1
        );
        $loserRound = $result->fetch_array();
        $result->free();

        if (isset($loserRound['id'])) {
            self::createMatchForTeamAndRound(
                $websoccer,
                $db,
                $loserTeamId,
                $loserRound['id'],
                $loserRound['firstround_date'],
                $loserRound['secondround_date'],
                $cupName,
                $loserRound['name']
            );
        }
    }

    /**
     * Resolves a conflict-free cup timestamp on a cup weekday (Wed/Thu/Fri, Spielplan 2 Saisons).
     * The kickoff time of the configured round date is kept.
     */
    private static function resolveCupMatchTimestamp(
        WebSoccer $websoccer,
        DbConnection $db,
        array $teamIds,
        $configuredTimestamp
    ) {
        $configuredTimestamp = (int) $configuredTimestamp;

        if (
            $configuredTimestamp <= 0
            || !class_exists('SeasonRolloverScheduleService')
            || !SeasonRolloverScheduleService::teamsHaveMatchOnDay(
                $websoccer,
                $db,
                $teamIds,
                $configuredTimestamp
            )
        ) {
            return $configuredTimestamp;
        }

        return SeasonRolloverScheduleService::findAvailableTimestampForTeams(
            $websoccer,
            $db,
            $teamIds,
            $configuredTimestamp,
            SeasonRolloverScheduleService::getCupWeekdays(),
            array(array(
                (int) date('G', $configuredTimestamp),
                (int) date('i', $configuredTimestamp)
            )),
            8
        );
    }

    /**
     * Adds Task-1007 neutral stadium to a final match row.
     */
    private static function buildCupMatchColumns(
        WebSoccer $websoccer,
        DbConnection $db,
        $roundId,
        $cupName,
        $cupRound,
        $homeTeam,
        $guestTeam,
        $timestamp
    ) {
        $columns = array(
            'spieltyp' => 'Pokalspiel',
            'pokalname' => $cupName,
            'pokalrunde' => $cupRound,
            'home_verein' => (int) $homeTeam,
            'gast_verein' => (int) $guestTeam,
            'datum' => (int) $timestamp
        );

        if (class_exists('InternationalCupFinalDataService')) {
            $stadiumId = InternationalCupFinalDataService::getFinalStadiumIdForRound(
                $websoccer,
                $db,
                (string) $cupName,
                (int) $roundId,
                array((int) $homeTeam, (int) $guestTeam)
            );

            if ($stadiumId > 0) {
                $columns['stadion_id'] = (int) $stadiumId;
            }
        }

        return $columns;
    }

    /**
     * Checks if this match is the last group-stage match and creates following matches.
     */
    public static function checkIfMatchIsLastMatchOfGroupRoundAndCreateFollowingMatches(
        WebSoccer $websoccer,
        DbConnection $db,
        SimulationMatch $match
    ) {
        if (!strlen($match->cupRoundGroup)) {
            return;
        }

        $result = $db->querySelect(
            'COUNT(*) AS hits',
            $websoccer->getConfig('db_prefix') . '_spiel',
            'berechnet = \'0\' AND pokalname = \'%s\' AND pokalrunde = \'%s\' AND id != %d',
            array($match->cupName, $match->cupRoundName, $match->id)
        );
        $openMatches = $result->fetch_array();
        $result->free();

        if (isset($openMatches['hits']) && $openMatches['hits']) {
            return;
        }

        $columns = array();
        $columns['N.cup_round_id'] = 'round_id';
        $columns['N.groupname'] = 'groupname';
        $columns['N.rank'] = 'rank';
        $columns['N.target_cup_round_id'] = 'target_cup_round_id';

        $fromTable = $websoccer->getConfig('db_prefix') . '_cup_round_group_next AS N';
        $fromTable .= ' INNER JOIN ' . $websoccer->getConfig('db_prefix') . '_cup_round AS R ON N.cup_round_id = R.id';
        $fromTable .= ' INNER JOIN ' . $websoccer->getConfig('db_prefix') . '_cup AS C ON R.cup_id = C.id';

        $result = $db->querySelect(
            $columns,
            $fromTable,
            'C.name = \'%s\' AND R.name = \'%s\'',
            array($match->cupName, $match->cupRoundName)
        );

        $nextConfigs = array();
        $roundId = null;

        while ($nextConfig = $result->fetch_array()) {
            $nextConfigs[$nextConfig['groupname']]['' . $nextConfig['rank']] = $nextConfig['target_cup_round_id'];
            $roundId = $nextConfig['round_id'];
        }
        $result->free();

        if (empty($nextConfigs) || $roundId === null) {
            return;
        }

        $nextRoundTeams = array();

        foreach ($nextConfigs as $groupName => $rankings) {
            $teamsInGroup = CupsDataService::getTeamsOfCupGroupInRankingOrder(
                $websoccer,
                $db,
                $roundId,
                $groupName
            );

            for ($teamRank = 1; $teamRank <= count($teamsInGroup); $teamRank++) {
                $configIndex = '' . $teamRank;
                if (isset($rankings[$configIndex])) {
                    $team = $teamsInGroup[$teamRank - 1];
                    $targetRound = $rankings[$configIndex];
                    $nextRoundTeams[$targetRound][] = $team['id'];
                }
            }
        }

        self::createMatchesAfterGroupStage($websoccer, $db, $match->cupName, $nextRoundTeams);
    }

    /**
     * CM23 Task 1105: creates the knock-out matches after the group stage, at most once.
     *
     * Runs in one transaction. The target rounds are locked (cup_round row, FOR UPDATE) and a
     * target round is skipped if any of its qualified teams already has a match in it - e.g.
     * because the last group match was simulated twice. Checked per team instead of "round is
     * empty", so a target round fed from several sources still works.
     *
     * @param array $nextRoundTeams target round id => list of qualified team ids
     */
    private static function createMatchesAfterGroupStage(WebSoccer $websoccer, DbConnection $db, $cupName, array $nextRoundTeams) {
        $ownTransaction = !self::$inCupTransaction;
        if ($ownTransaction) {
            $db->connection->begin_transaction();
            self::$inCupTransaction = TRUE;
        }

        try {
            $targetRoundIds = array_map('intval', array_keys($nextRoundTeams));
            sort($targetRoundIds);
            if (count($targetRoundIds)) {
                $lockResult = $db->executeQuery(
                    'SELECT id FROM ' . $websoccer->getConfig('db_prefix') . '_cup_round'
                    . ' WHERE id IN (' . implode(',', $targetRoundIds) . ') ORDER BY id FOR UPDATE'
                );
                $lockResult->free();
            }

            self::insertMatchesAfterGroupStage($websoccer, $db, $cupName, $nextRoundTeams);

            if ($ownTransaction) {
                $db->connection->commit();
            }
        } catch (Exception $e) {
            if ($ownTransaction) {
                $db->connection->rollback();
            }
            throw $e;
        } finally {
            if ($ownTransaction) {
                self::$inCupTransaction = FALSE;
            }
        }
    }

    /**
     * CM23 Task 1105: insert part of the group stage transition (logic unchanged apart from the
     * "already created" check). Must run inside the transaction of createMatchesAfterGroupStage().
     */
    private static function insertMatchesAfterGroupStage(WebSoccer $websoccer, DbConnection $db, $cupName, array $nextRoundTeams) {
        $matchTable = $websoccer->getConfig('db_prefix') . '_spiel';

        foreach ($nextRoundTeams as $nextRoundId => $teamIds) {
            $result = $db->querySelect(
                'name,firstround_date,secondround_date',
                $websoccer->getConfig('db_prefix') . '_cup_round',
                'id = %d',
                $nextRoundId
            );
            $roundInfo = $result->fetch_array();
            $result->free();

            if (!$roundInfo) {
                continue;
            }

            // CM23 Task 1105: transition into this round already done?
            foreach ($teamIds as $qualifiedTeamId) {
                if (self::isTeamScheduledInRound($websoccer, $db, (int) $qualifiedTeamId, $cupName, $roundInfo['name'])) {
                    error_log('CM23 Task 1105: knock-out matches for ' . $cupName . ' / ' . $roundInfo['name']
                        . ' already exist (team ' . (int) $qualifiedTeamId . ' is scheduled) - skipped.');
                    continue 2;
                }
            }

            if (count($teamIds) % 2) {
                error_log('CM23 Task 1105: odd number of qualified teams (' . count($teamIds) . ') for '
                    . $cupName . ' / ' . $roundInfo['name'] . ' - one team gets no match.');
            }

            $teams = $teamIds;
            shuffle($teams);

            while (count($teams) > 1) {
                $homeTeam = array_pop($teams);
                $guestTeam = array_pop($teams);

                $firstRoundDate = self::resolveCupMatchTimestamp(
                    $websoccer,
                    $db,
                    array($homeTeam, $guestTeam),
                    $roundInfo['firstround_date']
                );

                $db->queryInsert(
                    self::buildCupMatchColumns(
                        $websoccer,
                        $db,
                        $nextRoundId,
                        $cupName,
                        $roundInfo['name'],
                        $homeTeam,
                        $guestTeam,
                        $firstRoundDate
                    ),
                    $matchTable
                );

                if ($roundInfo['secondround_date']) {
                    $secondRoundDate = self::resolveCupMatchTimestamp(
                        $websoccer,
                        $db,
                        array($homeTeam, $guestTeam),
                        $roundInfo['secondround_date']
                    );

                    $db->queryInsert(
                        self::buildCupMatchColumns(
                            $websoccer,
                            $db,
                            $nextRoundId,
                            $cupName,
                            $roundInfo['name'],
                            $guestTeam,
                            $homeTeam,
                            $secondRoundDate
                        ),
                        $matchTable
                    );
                }
            }
        }
    }

    /**
     * Either waits for an opponent or creates the next knock-out match.
     *
     * CM23 Task 1104:
     * - aborts if the team is already waiting in or already scheduled for the target round
     * - never pairs a team with itself
     * - skips (and removes) stale pending entries of teams already scheduled in the round
     * - reads the pending rows with FOR UPDATE inside a transaction (own one, or the one
     *   opened by createNextRoundMatchAndPayAwards)
     */
    private static function createMatchForTeamAndRound(
        WebSoccer $websoccer,
        DbConnection $db,
        $teamId,
        $roundId,
        $firstRoundDate,
        $secondRoundDate,
        $cupName,
        $cupRound
    ) {
        $ownTransaction = !self::$inCupTransaction;
        if ($ownTransaction) {
            $db->connection->begin_transaction();
            self::$inCupTransaction = TRUE;
        }

        try {
            self::pairTeamForRound(
                $websoccer,
                $db,
                (int) $teamId,
                (int) $roundId,
                $firstRoundDate,
                $secondRoundDate,
                $cupName,
                $cupRound
            );

            if ($ownTransaction) {
                $db->connection->commit();
            }
        } catch (Exception $e) {
            if ($ownTransaction) {
                $db->connection->rollback();
            }
            throw $e;
        } finally {
            if ($ownTransaction) {
                self::$inCupTransaction = FALSE;
            }
        }
    }

    /**
     * CM23 Task 1104: pairing logic. Must run inside a transaction.
     */
    private static function pairTeamForRound(
        WebSoccer $websoccer,
        DbConnection $db,
        $teamId,
        $roundId,
        $firstRoundDate,
        $secondRoundDate,
        $cupName,
        $cupRound
    ) {
        $pendingTable = $websoccer->getConfig('db_prefix') . '_cup_round_pending';
        $matchTable = $websoccer->getConfig('db_prefix') . '_spiel';

        // lock all waiting teams of the target round
        $result = $db->executeQuery(
            'SELECT team_id FROM ' . $pendingTable
            . ' WHERE cup_round_id = ' . (int) $roundId
            . ' FOR UPDATE'
        );
        $waitingTeamIds = array();
        while ($row = $result->fetch_assoc()) {
            $waitingTeamIds[] = (int) $row['team_id'];
        }
        $result->free();

        // team already waiting -> nothing to do
        if (in_array($teamId, $waitingTeamIds, TRUE)) {
            error_log('CM23 Task 1104: team ' . $teamId . ' already waiting in cup round ' . $roundId . ' - skipped.');
            return;
        }

        // team already scheduled in target round -> nothing to do
        if (self::isTeamScheduledInRound($websoccer, $db, $teamId, $cupName, $cupRound)) {
            error_log('CM23 Task 1104: team ' . $teamId . ' already scheduled in ' . $cupName . ' / ' . $cupRound . ' - skipped.');
            return;
        }

        // find a valid waiting opponent (never the team itself, never one already scheduled)
        $opponentId = 0;
        foreach ($waitingTeamIds as $waitingTeamId) {
            if ($waitingTeamId === $teamId) {
                continue;
            }

            if (self::isTeamScheduledInRound($websoccer, $db, $waitingTeamId, $cupName, $cupRound)) {
                $db->queryDelete(
                    $pendingTable,
                    'team_id = %d AND cup_round_id = %d',
                    array($waitingTeamId, $roundId)
                );
                error_log('CM23 Task 1104: stale pending entry removed - team ' . $waitingTeamId
                    . ' is already scheduled in ' . $cupName . ' / ' . $cupRound . '.');
                continue;
            }

            $opponentId = $waitingTeamId;
            break;
        }

        if (!$opponentId) {
            $db->queryInsert(
                array('team_id' => $teamId, 'cup_round_id' => $roundId),
                $pendingTable
            );
            return;
        }

        if (SimulationHelper::selectItemFromProbabilities(array(1 => 50, 0 => 50))) {
            $homeTeam = $teamId;
            $guestTeam = $opponentId;
        } else {
            $homeTeam = $opponentId;
            $guestTeam = $teamId;
        }

        $firstRoundDate = self::resolveCupMatchTimestamp(
            $websoccer,
            $db,
            array($homeTeam, $guestTeam),
            $firstRoundDate
        );

        $db->queryInsert(
            self::buildCupMatchColumns(
                $websoccer,
                $db,
                $roundId,
                $cupName,
                $cupRound,
                $homeTeam,
                $guestTeam,
                $firstRoundDate
            ),
            $matchTable
        );

        if ($secondRoundDate) {
            $secondRoundDate = self::resolveCupMatchTimestamp(
                $websoccer,
                $db,
                array($homeTeam, $guestTeam),
                $secondRoundDate
            );

            $db->queryInsert(
                self::buildCupMatchColumns(
                    $websoccer,
                    $db,
                    $roundId,
                    $cupName,
                    $cupRound,
                    $guestTeam,
                    $homeTeam,
                    $secondRoundDate
                ),
                $matchTable
            );
        }

        $db->queryDelete(
            $pendingTable,
            'team_id = %d AND cup_round_id = %d',
            array($opponentId, $roundId)
        );
    }

    /**
     * CM23 Task 1104: TRUE if the team already has a match in the given cup round.
     */
    private static function isTeamScheduledInRound(WebSoccer $websoccer, DbConnection $db, $teamId, $cupName, $cupRound) {
        $result = $db->querySelect(
            'COUNT(*) AS hits',
            $websoccer->getConfig('db_prefix') . '_spiel',
            'spieltyp = \'Pokalspiel\' AND pokalname = \'%s\' AND pokalrunde = \'%s\' AND (home_verein = %d OR gast_verein = %d)',
            array($cupName, $cupRound, $teamId, $teamId)
        );
        $row = $result->fetch_array();
        $result->free();

        return isset($row['hits']) && (int) $row['hits'] > 0;
    }
}
?>

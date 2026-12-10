<?php
/******************************************************

  This file is part of OpenWebSoccer-Sim.
  CM23 Task 1117b | 17.11.2026 | Freundschaftsspiele (Profis)

******************************************************/

/**
 * Freundschaftsspiele fuer Profimannschaften.
 *
 * Ablauf wie bei Jugend-Freundschaftsspielen: Ein Verein stellt ein Gesuch (Termin) ein,
 * ein anderer Verein nimmt es an. Dadurch entsteht ein Spiel vom Typ 'Freundschaft'.
 *
 * Regeln:
 * - an jedem Tag, an dem keiner der beiden Vereine ein anderes Spiel hat
 *   (Spielplan 2 Saisons; erlaubte Wochentage per friendly_weekdays, Standard alle)
 * - max. friendly_max_per_week Freundschaftsspiele je Verein und Kalenderwoche (Mo-So)
 * - Zuschauereinnahmen 50/50 (SimulationAudienceCalculator)
 * - CPU-Vereine nehmen Gesuche zufaellig an und stellen selbst Gesuche ein
 * - offizielle Spiele haben Vorrang: kollidiert ein Liga-/Pokalspiel nachtraeglich,
 *   wird das Freundschaftsspiel abgesagt
 */
class FriendlyMatchDataService {

    const MATCH_TYPE = 'Freundschaft';

    private static function cfg(WebSoccer $websoccer, $key, $default) {
        try {
            $value = $websoccer->getConfig($key);
            return ($value === null || $value === '') ? $default : $value;
        } catch (Exception $e) {
            return $default;
        }
    }

    private static function prefix(WebSoccer $websoccer) {
        return $websoccer->getConfig('db_prefix');
    }

    private static function requestTable(WebSoccer $websoccer) {
        return self::prefix($websoccer) . '_friendlymatch_request';
    }

    public static function isEnabled(WebSoccer $websoccer) {
        return (bool) (int) self::cfg($websoccer, 'friendly_enabled', 1);
    }

    public static function getMaxPerWeek(WebSoccer $websoccer) {
        return max(1, (int) self::cfg($websoccer, 'friendly_max_per_week', 1));
    }

    public static function getAllowedWeekdays(WebSoccer $websoccer) {
        // ISO-8601: 1 = Montag ... 7 = Sonntag. Liga: Sa-Di, Pokale: Mi-Fr.
        // Spielplan 2 Saisons: Standard alle Tage; ob der Verein frei ist, prüft validateTeamForDate.
        $days = array();
        foreach (explode(',', (string) self::cfg($websoccer, 'friendly_weekdays', '1,2,3,4,5,6,7')) as $day) {
            $day = (int) trim($day);
            if ($day >= 1 && $day <= 7) {
                $days[] = $day;
            }
        }
        return count($days) ? $days : array(1, 2, 3, 4, 5, 6, 7);
    }

    private static function getKickoff(WebSoccer $websoccer) {
        $parts = explode(':', (string) self::cfg($websoccer, 'friendly_kickoff_time', '15:00'));
        $hour = max(0, min(23, (int) $parts[0]));
        $minute = isset($parts[1]) ? max(0, min(59, (int) $parts[1])) : 0;
        return array($hour, $minute);
    }

    private static function getAcceptHoursInAdvance(WebSoccer $websoccer) {
        return max(0, (int) self::cfg($websoccer, 'friendly_accept_hours_in_advance', 2));
    }

    private static function dayStart($timestamp) {
        return mktime(0, 0, 0, (int) date('n', $timestamp), (int) date('j', $timestamp), (int) date('Y', $timestamp));
    }

    private static function weekStart($timestamp) {
        $dayStart = self::dayStart($timestamp);
        $weekday = (int) date('N', $dayStart);
        return mktime(0, 0, 0, (int) date('n', $dayStart), (int) date('j', $dayStart) - ($weekday - 1), (int) date('Y', $dayStart));
    }

    private static function weekEnd($timestamp) {
        $start = self::weekStart($timestamp);
        return mktime(0, 0, 0, (int) date('n', $start), (int) date('j', $start) + 7, (int) date('Y', $start));
    }

    /* ---------------------------------------------------------------
     * Pruefungen
     * --------------------------------------------------------------- */

    /**
     * Hat der Verein an diesem Tag irgendein Spiel (auch Freundschaftsspiel)?
     */
    public static function teamHasMatchOnDay(WebSoccer $websoccer, DbConnection $db, $teamId, $timestamp, $officialOnly = FALSE) {
        $dayStart = self::dayStart($timestamp);
        $nextDay = mktime(0, 0, 0, (int) date('n', $dayStart), (int) date('j', $dayStart) + 1, (int) date('Y', $dayStart));
        $where = 'datum >= %d AND datum < %d AND (home_verein = %d OR gast_verein = %d)';
        if ($officialOnly) {
            $where .= " AND spieltyp <> '" . self::MATCH_TYPE . "'";
        }
        $result = $db->querySelect('id', self::prefix($websoccer) . '_spiel', $where,
            array($dayStart, $nextDay, (int) $teamId, (int) $teamId), 1);
        $row = $result->fetch_array();
        $result->free();
        return $row ? TRUE : FALSE;
    }

    /**
     * Freundschaftsspiele (angesetzt/gespielt) des Vereins in der Kalenderwoche.
     */
    public static function countFriendliesInWeek(WebSoccer $websoccer, DbConnection $db, $teamId, $timestamp) {
        $result = $db->querySelect('COUNT(*) AS hits', self::prefix($websoccer) . '_spiel',
            "spieltyp = '" . self::MATCH_TYPE . "' AND datum >= %d AND datum < %d AND (home_verein = %d OR gast_verein = %d)",
            array(self::weekStart($timestamp), self::weekEnd($timestamp), (int) $teamId, (int) $teamId), 1);
        $row = $result->fetch_array();
        $result->free();
        return $row ? (int) $row['hits'] : 0;
    }

    private static function countOpenRequestsInWeek(WebSoccer $websoccer, DbConnection $db, $teamId, $timestamp, $excludeRequestId = 0) {
        $result = $db->querySelect('COUNT(*) AS hits', self::requestTable($websoccer),
            'team_id = %d AND matchdate >= %d AND matchdate < %d AND id <> %d',
            array((int) $teamId, self::weekStart($timestamp), self::weekEnd($timestamp), (int) $excludeRequestId), 1);
        $row = $result->fetch_array();
        $result->free();
        return $row ? (int) $row['hits'] : 0;
    }

    private static function countOpenRequestsOfTeam(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $result = $db->querySelect('COUNT(*) AS hits', self::requestTable($websoccer), 'team_id = %d', (int) $teamId, 1);
        $row = $result->fetch_array();
        $result->free();
        return $row ? (int) $row['hits'] : 0;
    }

    private static function countAvailablePlayers(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $result = $db->querySelect('COUNT(*) AS hits', self::prefix($websoccer) . '_spieler',
            "verein_id = %d AND status = '1' AND verletzt = 0", (int) $teamId, 1);
        $row = $result->fetch_array();
        $result->free();
        return $row ? (int) $row['hits'] : 0;
    }

    /**
     * Prueft einen Termin fuer einen Verein. Liefert '' oder den Message-Key des Fehlers.
     */
    private static function validateTeamForDate(WebSoccer $websoccer, DbConnection $db, $teamId, $matchdate, $ownRequestId = 0) {
        if (!in_array((int) date('N', $matchdate), self::getAllowedWeekdays($websoccer))) {
            return 'friendly_err_invalid_date';
        }
        if (self::teamHasMatchOnDay($websoccer, $db, $teamId, $matchdate)) {
            return 'friendly_err_team_has_match';
        }
        $planned = self::countFriendliesInWeek($websoccer, $db, $teamId, $matchdate)
            + self::countOpenRequestsInWeek($websoccer, $db, $teamId, $matchdate, $ownRequestId);
        if ($planned >= self::getMaxPerWeek($websoccer)) {
            return 'friendly_err_week_limit';
        }
        if (self::countAvailablePlayers($websoccer, $db, $teamId) < 11) {
            return 'friendly_err_not_enough_players';
        }
        return '';
    }

    /* ---------------------------------------------------------------
     * Termine
     * --------------------------------------------------------------- */

    /**
     * Moegliche Termine (Timestamp => Label) fuer den Verein.
     */
    public static function getDateOptions(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $options = array();
        $maxDays = max(1, (int) self::cfg($websoccer, 'friendly_max_futuredays', 14));
        list($hour, $minute) = self::getKickoff($websoccer);
        $now = $websoccer->getNowAsTimestamp();
        $boundary = $now + 3600 * self::getAcceptHoursInAdvance($websoccer);
        $dateFormat = $websoccer->getConfig('datetime_format');

        for ($day = 0; $day <= $maxDays; $day++) {
            $candidate = mktime($hour, $minute, 0, (int) date('n', $now), (int) date('j', $now) + $day, (int) date('Y', $now));
            if ($candidate <= $boundary) {
                continue;
            }
            if (self::validateTeamForDate($websoccer, $db, $teamId, $candidate) !== '') {
                continue;
            }
            $options[$candidate] = date($dateFormat, $candidate);
        }
        return $options;
    }

    /* ---------------------------------------------------------------
     * Gesuche
     * --------------------------------------------------------------- */

    public static function createRequest(WebSoccer $websoccer, DbConnection $db, $teamId, $matchdate, $isComputer = FALSE) {
        $teamId = (int) $teamId;
        $matchdate = (int) $matchdate;

        if (!$isComputer) {
            $maxOpen = max(1, (int) self::cfg($websoccer, 'friendly_max_open_requests', 2));
            if (self::countOpenRequestsOfTeam($websoccer, $db, $teamId) >= $maxOpen) {
                throw new Exception('friendly_err_too_many_requests');
            }
        }

        $options = self::getDateOptions($websoccer, $db, $teamId);
        if (!isset($options[$matchdate])) {
            $error = self::validateTeamForDate($websoccer, $db, $teamId, $matchdate);
            throw new Exception(strlen($error) ? $error : 'friendly_err_invalid_date');
        }

        $db->queryInsert(array(
            'team_id' => $teamId,
            'matchdate' => $matchdate,
            'created_date' => $websoccer->getNowAsTimestamp(),
            'is_computer' => $isComputer ? '1' : '0',
            'cpu_last_check' => 0
        ), self::requestTable($websoccer));

        return $db->getLastInsertedId();
    }

    public static function getRequestById(WebSoccer $websoccer, DbConnection $db, $requestId) {
        $result = $db->querySelect('*', self::requestTable($websoccer), 'id = %d', (int) $requestId, 1);
        $row = $result->fetch_array();
        $result->free();
        return $row ? $row : array();
    }

    public static function cancelRequest(WebSoccer $websoccer, DbConnection $db, $requestId, $teamId) {
        $request = self::getRequestById($websoccer, $db, $requestId);
        if (!$request) {
            throw new Exception('friendly_err_request_not_found');
        }
        if ((int) $request['team_id'] !== (int) $teamId) {
            throw new Exception('friendly_err_not_own_request');
        }
        $db->queryDelete(self::requestTable($websoccer), 'id = %d', (int) $requestId);
    }

    /**
     * Nimmt ein Gesuch an und legt das Spiel an. Heimverein = Verein, der das Gesuch gestellt hat.
     *
     * @return int ID des neuen Spiels
     */
    public static function acceptRequest(WebSoccer $websoccer, DbConnection $db, $requestId, $acceptingTeamId) {
        $acceptingTeamId = (int) $acceptingTeamId;

        $db->connection->begin_transaction();
        try {
            $request = self::getRequestById($websoccer, $db, $requestId);
            if (!$request) {
                throw new Exception('friendly_err_request_not_found');
            }

            $homeTeamId = (int) $request['team_id'];
            $matchdate = (int) $request['matchdate'];

            if ($homeTeamId === $acceptingTeamId) {
                throw new Exception('friendly_err_own_request');
            }
            if ($matchdate <= $websoccer->getNowAsTimestamp() + 3600 * self::getAcceptHoursInAdvance($websoccer)) {
                throw new Exception('friendly_err_too_late');
            }

            $error = self::validateTeamForDate($websoccer, $db, $acceptingTeamId, $matchdate);
            if ($error !== '') {
                throw new Exception($error);
            }
            // Gastgeber: sein eigenes Gesuch zaehlt nicht doppelt.
            $error = self::validateTeamForDate($websoccer, $db, $homeTeamId, $matchdate, (int) $request['id']);
            if ($error !== '') {
                throw new Exception('friendly_err_opponent_unavailable');
            }

            $db->queryInsert(array(
                'spieltyp' => self::MATCH_TYPE,
                'elfmeter' => '0',
                'datum' => $matchdate,
                'home_verein' => $homeTeamId,
                'gast_verein' => $acceptingTeamId
            ), self::prefix($websoccer) . '_spiel');
            $matchId = (int) $db->getLastInsertedId();

            $db->queryDelete(self::requestTable($websoccer), 'id = %d', (int) $request['id']);

            $db->connection->commit();
        } catch (Exception $e) {
            $db->connection->rollback();
            throw $e;
        }

        $homeTeam = TeamsDataService::getTeamSummaryById($websoccer, $db, $homeTeamId);
        $guestTeam = TeamsDataService::getTeamSummaryById($websoccer, $db, $acceptingTeamId);
        if ($homeTeam && (int) $homeTeam['user_id'] > 0 && $guestTeam) {
            NotificationsDataService::createNotification($websoccer, $db, (int) $homeTeam['user_id'],
                'friendly_accept_notification',
                array('team' => $guestTeam['team_name'], 'date' => $websoccer->getFormattedDatetime($matchdate)),
                'friendly_accept', 'myschedule', null, $homeTeamId);
        }

        return $matchId;
    }

    public static function deleteInvalidOpenRequests(WebSoccer $websoccer, DbConnection $db) {
        $boundary = $websoccer->getNowAsTimestamp() + 3600 * self::getAcceptHoursInAdvance($websoccer);
        $db->queryDelete(self::requestTable($websoccer), 'matchdate <= %d', $boundary);
    }

    public static function countRequests(WebSoccer $websoccer, DbConnection $db) {
        $result = $db->querySelect('COUNT(*) AS hits', self::requestTable($websoccer) . ' AS R INNER JOIN '
            . self::prefix($websoccer) . '_verein AS C ON C.id = R.team_id', "C.status = '1'");
        $row = $result->fetch_array();
        $result->free();
        return $row ? (int) $row['hits'] : 0;
    }

    public static function getRequests(WebSoccer $websoccer, DbConnection $db, $startIndex, $entriesPerPage) {
        $prefix = self::prefix($websoccer);
        $columns = array(
            'R.id' => 'request_id',
            'R.matchdate' => 'matchdate',
            'R.is_computer' => 'is_computer',
            'C.id' => 'team_id',
            'C.name' => 'team_name',
            'C.strength' => 'team_strength',
            'L.name' => 'league_name',
            'U.id' => 'user_id',
            'U.nick' => 'user_nick',
            'U.email' => 'user_email',
            'U.picture' => 'user_picture'
        );
        $fromTable = self::requestTable($websoccer) . ' AS R';
        $fromTable .= ' INNER JOIN ' . $prefix . '_verein AS C ON C.id = R.team_id';
        $fromTable .= ' LEFT JOIN ' . $prefix . '_liga AS L ON L.id = C.liga_id';
        $fromTable .= ' LEFT JOIN ' . $prefix . '_user AS U ON U.id = C.user_id AND C.user_id > 0';

        $requests = array();
        $result = $db->querySelect($columns, $fromTable, "C.status = '1' ORDER BY R.matchdate ASC, R.id ASC", null,
            (int) $startIndex . ',' . (int) $entriesPerPage);
        while ($request = $result->fetch_array()) {
            if (!empty($request['user_id'])) {
                $request['user_picture'] = UsersDataService::getUserProfilePicture($websoccer, $request['user_picture'], $request['user_email']);
            }
            $requests[] = $request;
        }
        $result->free();
        return $requests;
    }

    /* ---------------------------------------------------------------
     * Regelmaessige Verarbeitung (reload_content.php)
     * --------------------------------------------------------------- */

    public static function processScheduled(WebSoccer $websoccer, DbConnection $db) {
        $stats = array('expired' => 0, 'cancelled' => 0, 'cpu_accepted' => 0, 'cpu_created' => 0);
        if (!self::isEnabled($websoccer)) {
            return $stats;
        }

        self::deleteInvalidOpenRequests($websoccer, $db);
        $stats['cancelled'] = self::cancelConflictingFriendlies($websoccer, $db);

        if ((int) self::cfg($websoccer, 'friendly_cpu_accept', 1)) {
            $stats['cpu_accepted'] = self::computerAcceptRequests($websoccer, $db);
        }
        if ((int) self::cfg($websoccer, 'friendly_cpu_create_requests', 1)) {
            $stats['cpu_created'] = self::computerCreateRequests($websoccer, $db);
        }
        return $stats;
    }

    /**
     * Offizielle Spiele haben Vorrang: Freundschaftsspiele am selben Tag werden abgesagt.
     */
    public static function cancelConflictingFriendlies(WebSoccer $websoccer, DbConnection $db) {
        $prefix = self::prefix($websoccer);
        $result = $db->executeQuery(
            "SELECT F.id, F.datum, F.home_verein, F.gast_verein
             FROM {$prefix}_spiel F
             WHERE F.spieltyp = '" . self::MATCH_TYPE . "' AND F.berechnet != '1'
               AND EXISTS (
                   SELECT 1 FROM {$prefix}_spiel O
                   WHERE O.id <> F.id AND O.spieltyp <> '" . self::MATCH_TYPE . "'
                     AND O.datum >= UNIX_TIMESTAMP(DATE(FROM_UNIXTIME(F.datum)))
                     AND O.datum < UNIX_TIMESTAMP(DATE(FROM_UNIXTIME(F.datum)) + INTERVAL 1 DAY)
                     AND (O.home_verein IN (F.home_verein, F.gast_verein) OR O.gast_verein IN (F.home_verein, F.gast_verein))
               )"
        );
        $matches = array();
        while ($row = $result->fetch_array()) {
            $matches[] = $row;
        }
        $result->free();

        foreach ($matches as $match) {
            $db->queryDelete($prefix . '_aufstellung', 'match_id = %d', (int) $match['id']);
            $db->queryDelete($prefix . '_spiel', "id = %d AND berechnet != '1'", (int) $match['id']);

            $home = TeamsDataService::getTeamSummaryById($websoccer, $db, (int) $match['home_verein']);
            $guest = TeamsDataService::getTeamSummaryById($websoccer, $db, (int) $match['gast_verein']);
            foreach (array(array($home, $guest), array($guest, $home)) as $pair) {
                list($team, $opponent) = $pair;
                if ($team && $opponent && (int) $team['user_id'] > 0) {
                    NotificationsDataService::createNotification($websoccer, $db, (int) $team['user_id'],
                        'friendly_cancelled_notification',
                        array('team' => $opponent['team_name'], 'date' => $websoccer->getFormattedDatetime((int) $match['datum'])),
                        'friendly_cancelled', 'myschedule', null, (int) $team['team_id']);
                }
            }
        }
        return count($matches);
    }

    /**
     * CPU-Vereine nehmen offene Gesuche zufaellig an.
     *
     * Vorschlag:
     * - ein Gesuch wird fruehestens 30 Min. nach Erstellung und hoechstens alle 3 Stunden geprueft
     * - Grundchance friendly_cpu_accept_chance (35 %) je Pruefung
     *   +10 Prozentpunkte, wenn der anfragende Verein staerker ist (attraktiver Gegner),
     *   +15 Prozentpunkte, wenn das Spiel in weniger als 48 Stunden stattfindet
     * - Gegner: zufaelliger CPU-Verein mit aehnlicher Staerke (+/- 15, notfalls +/- 30),
     *   der an dem Tag frei ist und sein Wochenlimit nicht erreicht hat
     * - Gesuche von CPU-Vereinen werden nur von Managern angenommen (keine CPU-gegen-CPU-Spiele,
     *   spart Simulationslast), ausser friendly_cpu_vs_cpu = 1
     */
    public static function computerAcceptRequests(WebSoccer $websoccer, DbConnection $db) {
        $prefix = self::prefix($websoccer);
        $now = $websoccer->getNowAsTimestamp();
        $checkInterval = 3 * 3600;
        $minAge = 30 * 60;
        $baseChance = max(0, min(100, (int) self::cfg($websoccer, 'friendly_cpu_accept_chance', 35)));
        $cpuVsCpu = (int) self::cfg($websoccer, 'friendly_cpu_vs_cpu', 0);

        $where = 'R.created_date <= ' . ($now - $minAge) . ' AND R.cpu_last_check <= ' . ($now - $checkInterval);
        if (!$cpuVsCpu) {
            $where .= " AND R.is_computer = '0'";
        }
        $result = $db->executeQuery(
            "SELECT R.id, R.team_id, R.matchdate, C.strength
             FROM " . self::requestTable($websoccer) . " R
             INNER JOIN {$prefix}_verein C ON C.id = R.team_id
             WHERE " . $where . "
             ORDER BY R.matchdate ASC
             LIMIT 20"
        );
        $requests = array();
        while ($row = $result->fetch_array()) {
            $requests[] = $row;
        }
        $result->free();

        $accepted = 0;
        foreach ($requests as $request) {
            $db->queryUpdate(array('cpu_last_check' => $now), self::requestTable($websoccer), 'id = %d', (int) $request['id']);

            $chance = $baseChance;
            if ($request['matchdate'] - $now < 48 * 3600) {
                $chance += 15;
            }
            $requesterStrength = (int) $request['strength'];

            $candidate = self::findComputerOpponent($websoccer, $db, (int) $request['team_id'], $requesterStrength, (int) $request['matchdate'], 15);
            if (!$candidate) {
                $candidate = self::findComputerOpponent($websoccer, $db, (int) $request['team_id'], $requesterStrength, (int) $request['matchdate'], 30);
            }
            if (!$candidate) {
                continue;
            }
            if ($requesterStrength > (int) $candidate['strength']) {
                $chance += 10;
            }
            if (mt_rand(1, 100) > min(95, $chance)) {
                continue;
            }

            try {
                self::acceptRequest($websoccer, $db, (int) $request['id'], (int) $candidate['id']);
                $accepted++;
            } catch (Exception $e) {
                // Termin inzwischen belegt o. ae. - beim naechsten Durchlauf erneut
            }
        }
        return $accepted;
    }

    private static function findComputerOpponent(WebSoccer $websoccer, DbConnection $db, $requesterTeamId, $strength, $matchdate, $range) {
        $prefix = self::prefix($websoccer);
        $result = $db->executeQuery(
            "SELECT C.id, C.strength
             FROM {$prefix}_verein C
             WHERE C.status = '1' AND C.nationalteam != '1'
               AND (C.user_id IS NULL OR C.user_id = 0)
               AND C.id <> " . (int) $requesterTeamId . "
               AND C.strength BETWEEN " . ((int) $strength - (int) $range) . " AND " . ((int) $strength + (int) $range) . "
             ORDER BY RAND()
             LIMIT 15"
        );
        $candidates = array();
        while ($row = $result->fetch_array()) {
            $candidates[] = $row;
        }
        $result->free();

        foreach ($candidates as $candidate) {
            if (self::validateTeamForDate($websoccer, $db, (int) $candidate['id'], $matchdate) === '') {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * CPU-Vereine stellen selbst Gesuche ein (Angebote fuer Manager).
     * Je Durchlauf mit friendly_cpu_create_chance (10 %) ein neues Gesuch,
     * insgesamt hoechstens friendly_cpu_max_open_requests (8) offene CPU-Gesuche.
     */
    public static function computerCreateRequests(WebSoccer $websoccer, DbConnection $db) {
        $prefix = self::prefix($websoccer);
        $maxOpen = max(0, (int) self::cfg($websoccer, 'friendly_cpu_max_open_requests', 8));
        $chance = max(0, min(100, (int) self::cfg($websoccer, 'friendly_cpu_create_chance', 10)));

        $result = $db->querySelect('COUNT(*) AS hits', self::requestTable($websoccer), "is_computer = '1'");
        $row = $result->fetch_array();
        $result->free();
        $open = $row ? (int) $row['hits'] : 0;

        if ($open >= $maxOpen || mt_rand(1, 100) > $chance) {
            return 0;
        }

        $result = $db->executeQuery(
            "SELECT C.id
             FROM {$prefix}_verein C
             WHERE C.status = '1' AND C.nationalteam != '1'
               AND (C.user_id IS NULL OR C.user_id = 0)
               AND C.liga_id > 0
               AND NOT EXISTS (SELECT 1 FROM " . self::requestTable($websoccer) . " R WHERE R.team_id = C.id)
             ORDER BY RAND()
             LIMIT 5"
        );
        $teams = array();
        while ($row = $result->fetch_array()) {
            $teams[] = (int) $row['id'];
        }
        $result->free();

        foreach ($teams as $teamId) {
            $options = self::getDateOptions($websoccer, $db, $teamId);
            if (!count($options)) {
                continue;
            }
            $dates = array_keys($options);
            try {
                self::createRequest($websoccer, $db, $teamId, $dates[mt_rand(0, count($dates) - 1)], TRUE);
                return 1;
            } catch (Exception $e) {
                continue;
            }
        }
        return 0;
    }

    /* ---------------------------------------------------------------
     * Effekte
     * --------------------------------------------------------------- */

    /**
     * Anteil des Gastvereins an den Zuschauereinnahmen in Prozent.
     */
    public static function getGuestIncomeSharePercent(WebSoccer $websoccer) {
        return max(0, min(100, (int) self::cfg($websoccer, 'friendly_income_share_percent', 50)));
    }

    /**
     * Teamchemie-Faktor: Freundschaftsspiele der letzten 21 Tage.
     * 0 Spiele = 50 (neutral), 1 Spiel = 70, ab 2 Spielen = 85.
     */
    public static function getChemistryFactor(WebSoccer $websoccer, DbConnection $db, $teamId) {
        if (!self::isEnabled($websoccer)) {
            return array('score' => 50, 'detail' => '');
        }
        $since = $websoccer->getNowAsTimestamp() - 21 * 86400;
        $result = $db->querySelect('COUNT(*) AS hits', self::prefix($websoccer) . '_spiel',
            "spieltyp = '" . self::MATCH_TYPE . "' AND berechnet = '1' AND datum >= %d AND (home_verein = %d OR gast_verein = %d)",
            array($since, (int) $teamId, (int) $teamId), 1);
        $row = $result->fetch_array();
        $result->free();
        $count = $row ? (int) $row['hits'] : 0;

        $score = 50;
        if ($count >= 2) {
            $score = 85;
        } elseif ($count == 1) {
            $score = 70;
        }
        return array('score' => $score, 'detail' => $count . ' / 21 Tage');
    }

    /**
     * Zufriedenheit: Spieler mit wenig Einsatzzeit in der Saison freuen sich ueber Spielpraxis.
     */
    public static function applySatisfactionBonus(WebSoccer $websoccer, DbConnection $db, $playerId, $minutesPlayed) {
        if (!self::isEnabled($websoccer)) {
            return;
        }
        $bonus = max(0, (int) self::cfg($websoccer, 'friendly_satisfaction_bonus', 3));
        $maxSeasonMatches = max(0, (int) self::cfg($websoccer, 'friendly_satisfaction_max_season_matches', 5));
        $minMinutes = max(1, (int) self::cfg($websoccer, 'sim_played_min_minutes', 30));
        if ($bonus <= 0 || (int) $minutesPlayed < $minMinutes) {
            return;
        }

        $result = $db->querySelect('w_zufriedenheit, sa_spiele', self::prefix($websoccer) . '_spieler', 'id = %d', (int) $playerId, 1);
        $player = $result->fetch_array();
        $result->free();
        if (!$player || (int) $player['sa_spiele'] > $maxSeasonMatches) {
            return;
        }

        $db->queryUpdate(
            array('w_zufriedenheit' => min(100, (float) $player['w_zufriedenheit'] + $bonus)),
            self::prefix($websoccer) . '_spieler', 'id = %d', (int) $playerId);
    }
}

?>

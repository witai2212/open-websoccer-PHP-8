<?php
/******************************************************

  This file is part of OpenWebSoccer-Sim.
  CM23 | 10.12.2026 | Spielplan als Kalender

******************************************************/

/**
 * Stellt die Termine eines Vereins als Monatskalender bereit (Seite "myschedule").
 *
 * Quellen: Spiele (Liga, Pokal, Freundschaft), offene eigene Freundschaftsspiel-Gesuche,
 * Trainingslager (gebucht und abgeschlossen), Jugendspiele, Bautermine, eigene Transferauktionen.
 * Dazu Hinweise auf freie Tage (Freundschaftsspiel moeglich / Trainingslager ab hier buchbar).
 *
 * Nur lesend. Faellt eine Quelle aus, wird das protokolliert und der Rest trotzdem angezeigt.
 * Logging: error_log() im Projektformat "Datum | LEVEL | Komponente | Meldung".
 */
class ScheduleCalendarDataService {

    const COMPONENT = 'ScheduleCalendarDataService';
    const MIN_YEAR = 2000;
    const MAX_YEAR = 2099;

    /** Obergrenze fuer Datensaetze je Quelle und Monatsansicht. */
    const MAX_ROWS = 200;

    /**
     * @param string|null $month gewuenschter Monat als JJJJ-MM; ungueltige Werte ergeben den aktuellen Monat.
     * @return array Daten fuer die Monatsansicht.
     */
    public static function getCalendar(WebSoccer $websoccer, DbConnection $db, I18n $i18n, $teamId, $month = null) {
        $teamId = (int) $teamId;
        $now = (int) $websoccer->getNowAsTimestamp();
        list($year, $monthNo) = self::parseMonth($month, $now);

        // Raster: volle Wochen von Montag bis Sonntag
        $monthStart = mktime(0, 0, 0, $monthNo, 1, $year);
        $offset = (int) date('N', $monthStart) - 1;
        $cellCount = (int) (ceil(($offset + (int) date('t', $monthStart)) / 7) * 7);
        $gridStart = mktime(0, 0, 0, $monthNo, 1 - $offset, $year);
        $gridEnd = mktime(0, 0, 0, $monthNo, 1 - $offset + $cellCount, $year);

        $campMinDays = max(1, (int) self::cfg($websoccer, 'trainingcamp_min_days', 3));
        $campMaxDays = max($campMinDays, (int) self::cfg($websoccer, 'trainingcamp_max_days', 5));
        // Spiele etwas ueber das Raster hinaus laden, damit Luecken am Rasterende richtig bewertet werden
        $matchesEnd = $gridEnd + ($campMaxDays + 1) * 86400;

        $matches = self::load('matches', function () use ($websoccer, $db, $teamId, $gridStart, $matchesEnd) {
            return self::loadMatches($websoccer, $db, $teamId, $gridStart, $matchesEnd);
        });
        $requests = self::load('friendly requests', function () use ($websoccer, $db, $teamId) {
            return self::loadFriendlyRequests($websoccer, $db, $teamId);
        });
        $bookings = self::load('camp bookings', function () use ($websoccer, $db, $teamId) {
            return TrainingcampsDataService::getCampBookingsByTeam($websoccer, $db, $teamId);
        });
        $campReports = self::load('camp reports', function () use ($websoccer, $db, $teamId, $gridStart, $gridEnd) {
            return self::loadCampReports($websoccer, $db, $teamId, $gridStart, $gridEnd);
        });
        $youthMatches = self::load('youth matches', function () use ($websoccer, $db, $teamId, $gridStart, $gridEnd) {
            return self::loadYouthMatches($websoccer, $db, $teamId, $gridStart, $gridEnd);
        });
        $constructions = self::load('constructions', function () use ($websoccer, $db, $i18n, $teamId, $gridStart, $gridEnd) {
            return self::loadConstructions($websoccer, $db, $i18n, $teamId, $gridStart, $gridEnd);
        });
        $auctions = self::load('auctions', function () use ($websoccer, $db, $teamId, $gridStart, $gridEnd) {
            return self::loadAuctions($websoccer, $db, $teamId, $gridStart, $gridEnd);
        });

        // Trainingslager zuerst, damit der Balken in jeder Zelle oben liegt
        $events = array();
        $campDays = array();
        foreach (array_merge((array) $bookings, (array) $campReports) as $camp) {
            self::addCampEvents($events, $campDays, $camp, $gridStart, $gridEnd, $now);
        }

        $timed = array();
        foreach (array_merge((array) $matches, (array) $youthMatches) as $match) {
            $timed[] = self::toMatchEvent($match, $teamId);
        }
        foreach ((array) $requests as $request) {
            $timed[] = array('category' => 'friendly', 'kind' => 'request', 'date' => (int) $request['matchdate']);
        }
        $timed = array_merge($timed, (array) $constructions, (array) $auctions);
        usort($timed, function ($a, $b) {
            return $a['date'] <=> $b['date'];
        });
        foreach ($timed as $event) {
            if ($event['date'] >= $gridStart && $event['date'] < $gridEnd) {
                $events[date('Y-m-d', $event['date'])][] = $event;
            }
        }

        // Hinweise nur, wenn die dafuer noetigen Daten vollstaendig geladen wurden
        $friendlyHints = array();
        $campHints = array();
        if ($teamId > 0 && $matches !== null && $requests !== null && $bookings !== null) {
            $friendlyHints = (array) self::load('friendly hints', function () use ($websoccer, $db, $teamId, $requests, $campDays, $now, $gridStart, $gridEnd) {
                return self::getFriendlyHints($websoccer, $db, $teamId, $requests, $campDays, $now, $gridStart, $gridEnd);
            });
            $campHints = self::getCampHints($websoccer, $matches, $requests, $bookings, $now, $gridStart, $cellCount, $campMinDays, $campMaxDays);
        }

        $weeks = array();
        $todayKey = date('Y-m-d', $now);
        for ($i = 0; $i < $cellCount; $i++) {
            $timestamp = mktime(0, 0, 0, $monthNo, 1 - $offset + $i, $year);
            $key = date('Y-m-d', $timestamp);
            $weeks[(int) floor($i / 7)][] = array(
                'timestamp' => $timestamp,
                'day' => (int) date('j', $timestamp),
                'weekday' => (int) date('N', $timestamp),
                'in_month' => ((int) date('n', $timestamp) === $monthNo),
                'is_today' => ($key === $todayKey),
                'is_past' => ($key < $todayKey),
                'events' => isset($events[$key]) ? $events[$key] : array(),
                'friendly_hint' => isset($friendlyHints[$key]) ? $friendlyHints[$key] : 0,
                'camp_hint' => isset($campHints[$key]) ? $campHints[$key] : 0
            );
        }

        return array(
            'year' => $year,
            'month' => $monthNo,
            'is_current_month' => (date('Y-n', $now) === $year . '-' . $monthNo),
            'previous' => self::getNeighbourMonth($year, $monthNo, -1),
            'next' => self::getNeighbourMonth($year, $monthNo, 1),
            'weeks' => $weeks
        );
    }

    /* ---------------------------------------------------------------
     * Monat
     * --------------------------------------------------------------- */

    private static function parseMonth($month, $now) {
        if (is_string($month) && preg_match('/^(\d{4})-(\d{2})$/D', $month, $parts)) {
            $year = (int) $parts[1];
            $monthNo = (int) $parts[2];
            if ($year >= self::MIN_YEAR && $year <= self::MAX_YEAR && $monthNo >= 1 && $monthNo <= 12) {
                return array($year, $monthNo);
            }
        }
        return array((int) date('Y', $now), (int) date('n', $now));
    }

    private static function getNeighbourMonth($year, $monthNo, $step) {
        $timestamp = mktime(0, 0, 0, $monthNo + $step, 1, $year);
        $neighbourYear = (int) date('Y', $timestamp);
        if ($neighbourYear < self::MIN_YEAR || $neighbourYear > self::MAX_YEAR) {
            return '';
        }
        return date('Y-m', $timestamp);
    }

    /* ---------------------------------------------------------------
     * Quellen
     * --------------------------------------------------------------- */

    private static function loadMatches(WebSoccer $websoccer, DbConnection $db, $teamId, $from, $to) {
        return MatchesDataService::getMatchesByCondition($websoccer, $db,
            '(M.home_verein = %d OR M.gast_verein = %d) AND M.datum >= %d AND M.datum < %d ORDER BY M.datum ASC',
            array($teamId, $teamId, $from, $to), self::MAX_ROWS);
    }

    private static function loadFriendlyRequests(WebSoccer $websoccer, DbConnection $db, $teamId) {
        if (!self::isFriendlyEnabled($websoccer)) {
            return array();
        }
        return self::fetchAll($db, array('id' => 'id', 'matchdate' => 'matchdate'),
            $websoccer->getConfig('db_prefix') . '_friendlymatch_request',
            'team_id = %d ORDER BY matchdate ASC', array($teamId));
    }

    private static function loadCampReports(WebSoccer $websoccer, DbConnection $db, $teamId, $from, $to) {
        return self::fetchAll($db,
            array('camp_name' => 'name', 'date_start' => 'date_start', 'date_end' => 'date_end'),
            $websoccer->getConfig('db_prefix') . '_trainingslager_report',
            'team_id = %d AND date_end > %d AND date_start < %d ORDER BY date_start ASC',
            array($teamId, $from, $to));
    }

    private static function loadYouthMatches(WebSoccer $websoccer, DbConnection $db, $teamId, $from, $to) {
        if (!(int) self::cfg($websoccer, 'youth_enabled', 1)) {
            return array();
        }
        $prefix = $websoccer->getConfig('db_prefix');
        $rows = self::fetchAll($db,
            array(
                'M.id' => 'id',
                'M.matchdate' => 'date',
                'M.simulated' => 'simulated',
                'M.home_goals' => 'home_goals',
                'M.guest_goals' => 'guest_goals',
                'HOME.id' => 'home_id',
                'HOME.name' => 'home_team',
                'HOME.bild' => 'home_team_picture',
                'GUEST.id' => 'guest_id',
                'GUEST.name' => 'guest_team',
                'GUEST.bild' => 'guest_team_picture'
            ),
            $prefix . '_youthmatch AS M INNER JOIN ' . $prefix . '_verein AS HOME ON HOME.id = M.home_team_id'
                . ' INNER JOIN ' . $prefix . '_verein AS GUEST ON GUEST.id = M.guest_team_id',
            '(M.home_team_id = %d OR M.guest_team_id = %d) AND M.matchdate >= %d AND M.matchdate < %d ORDER BY M.matchdate ASC',
            array($teamId, $teamId, $from, $to));
        foreach ($rows as $index => $row) {
            $rows[$index]['type'] = 'youth';
        }
        return $rows;
    }

    private static function loadConstructions(WebSoccer $websoccer, DbConnection $db, I18n $i18n, $teamId, $from, $to) {
        $prefix = $websoccer->getConfig('db_prefix');
        $events = array();

        $rows = self::fetchAll($db, array('deadline' => 'deadline'), $prefix . '_stadium_construction',
            'team_id = %d AND deadline >= %d AND deadline < %d', array($teamId, $from, $to));
        foreach ($rows as $row) {
            $events[] = array('category' => 'construction', 'kind' => 'stadium', 'date' => (int) $row['deadline'], 'name' => '');
        }

        $rows = self::fetchAll($db, array('B.name' => 'name', 'BT.construction_deadline' => 'deadline'),
            $prefix . '_buildings_of_team AS BT INNER JOIN ' . $prefix . '_stadiumbuilding AS B ON B.id = BT.building_id',
            'BT.team_id = %d AND BT.construction_deadline >= %d AND BT.construction_deadline < %d', array($teamId, $from, $to));
        foreach ($rows as $row) {
            // Gebaeudenamen koennen Sprachschluessel sein (wie in StadiumEnvironmentModel)
            $name = $i18n->hasMessage($row['name']) ? $i18n->getMessage($row['name']) : $row['name'];
            $events[] = array('category' => 'construction', 'kind' => 'building', 'date' => (int) $row['deadline'], 'name' => $name);
        }
        return $events;
    }

    private static function loadAuctions(WebSoccer $websoccer, DbConnection $db, $teamId, $from, $to) {
        $rows = self::fetchAll($db,
            array('id' => 'id', 'vorname' => 'firstname', 'nachname' => 'lastname', 'kunstname' => 'pseudonym', 'transfer_ende' => 'transfer_end'),
            $websoccer->getConfig('db_prefix') . '_spieler',
            "verein_id = %d AND status = '1' AND transfermarkt = '1' AND transfer_ende >= %d AND transfer_ende < %d",
            array($teamId, $from, $to));
        $events = array();
        foreach ($rows as $row) {
            $name = strlen((string) $row['pseudonym']) ? $row['pseudonym'] : trim($row['firstname'] . ' ' . $row['lastname']);
            $events[] = array('category' => 'transfer', 'kind' => 'auction', 'date' => (int) $row['transfer_end'],
                'id' => (int) $row['id'], 'name' => $name);
        }
        return $events;
    }

    /* ---------------------------------------------------------------
     * Aufbereitung
     * --------------------------------------------------------------- */

    private static function toMatchEvent($match, $teamId) {
        $categories = array('Ligaspiel' => 'league', 'Freundschaft' => 'friendly', 'youth' => 'youth');
        $isHome = ((int) $match['home_id'] === $teamId);
        $isSimulated = ((string) $match['simulated'] === '1');
        $homeGoals = (int) $match['home_goals'];
        $guestGoals = (int) $match['guest_goals'];

        $outcome = '';
        if ($isSimulated) {
            $difference = $isHome ? $homeGoals - $guestGoals : $guestGoals - $homeGoals;
            $outcome = $difference > 0 ? 'win' : ($difference < 0 ? 'loss' : 'draw');
        }

        return array(
            'category' => isset($categories[$match['type']]) ? $categories[$match['type']] : 'cup',
            'kind' => 'match',
            'id' => (int) $match['id'],
            'date' => (int) $match['date'],
            'is_home' => $isHome,
            'opponent' => $isHome ? $match['guest_team'] : $match['home_team'],
            'home_team' => $match['home_team'],
            'home_picture' => $match['home_team_picture'],
            'guest_team' => $match['guest_team'],
            'guest_picture' => $match['guest_team_picture'],
            'simulated' => $isSimulated,
            'live' => (!$isSimulated && isset($match['minutes']) && (int) $match['minutes'] > 0),
            'home_goals' => $homeGoals,
            'guest_goals' => $guestGoals,
            'outcome' => $outcome,
            'cup_name' => isset($match['cup_name']) ? $match['cup_name'] : '',
            'cup_round' => isset($match['cup_round']) ? $match['cup_round'] : ''
        );
    }

    /**
     * Verteilt ein Trainingslager auf seine Tage. date_end ist 0 Uhr des Tages NACH dem Lager;
     * bei Zeitumstellung kann es 1 Uhr bzw. 23 Uhr des Vortages sein (Buchung rechnet mit 24-Stunden-Tagen).
     */
    private static function addCampEvents(&$events, &$campDays, $camp, $gridStart, $gridEnd, $now) {
        $start = (int) $camp['date_start'];
        $end = (int) $camp['date_end'];
        if ($start <= 0 || $end <= $start) {
            return;
        }
        $firstKey = date('Y-m-d', $start);
        $lastKey = date('Y-m-d', $end - 2 * 3600);
        $day = max($start, $gridStart);
        while ($day < $gridEnd && ($key = date('Y-m-d', $day)) <= $lastKey) {
            $campDays[$key] = TRUE;
            $events[$key][] = array(
                'category' => 'camp',
                'kind' => 'camp',
                'date' => $start,
                'name' => $camp['name'],
                'is_first' => ($key === $firstKey),
                'is_last' => ($key === $lastKey),
                'last_day' => $end - 2 * 3600,
                'is_active' => ($start <= $now && $now < $end)
            );
            $day = mktime(0, 0, 0, (int) date('n', $day), (int) date('j', $day) + 1, (int) date('Y', $day));
        }
    }

    /* ---------------------------------------------------------------
     * Freie Tage
     * --------------------------------------------------------------- */

    /**
     * Tage, an denen ein Freundschaftsspiel-Gesuch moeglich ist (Regeln aus FriendlyMatchDataService).
     *
     * @return array Tag (JJJJ-MM-TT) => Anstoss-Timestamp
     */
    private static function getFriendlyHints(WebSoccer $websoccer, DbConnection $db, $teamId, $requests, $campDays, $now, $gridStart, $gridEnd) {
        if (!self::isFriendlyEnabled($websoccer)) {
            return array();
        }
        $maxDays = max(1, (int) self::cfg($websoccer, 'friendly_max_futuredays', 14));
        if ($gridEnd <= $now || $gridStart > $now + ($maxDays + 1) * 86400) {
            return array();
        }
        if (count($requests) >= max(1, (int) self::cfg($websoccer, 'friendly_max_open_requests', 2))) {
            return array();
        }
        $hints = array();
        foreach (FriendlyMatchDataService::getDateOptions($websoccer, $db, $teamId) as $timestamp => $label) {
            $key = date('Y-m-d', $timestamp);
            if (!isset($campDays[$key])) {
                $hints[$key] = (int) $timestamp;
            }
        }
        return $hints;
    }

    /**
     * Tage, ab denen ein Trainingslager gebucht werden kann (gleiche Regeln wie BookCampController,
     * zusaetzlich gelten eigene offene Freundschaftsspiel-Gesuche als belegt).
     *
     * @return array Tag (JJJJ-MM-TT) => maximal moegliche Dauer in Tagen
     */
    private static function getCampHints(WebSoccer $websoccer, $matches, $requests, $bookings, $now, $gridStart, $cellCount, $minDays, $maxDays) {
        foreach ($bookings as $booking) {
            // abgelaufene Buchungen werden beim Oeffnen der Trainingslager-Seite abgeschlossen
            if ((int) $booking['date_end'] >= $now) {
                return array();
            }
        }

        $occupied = array();
        foreach ($matches as $match) {
            $occupied[] = (int) $match['date'];
        }
        foreach ($requests as $request) {
            $occupied[] = (int) $request['matchdate'];
        }

        $latestStart = $now + (int) self::cfg($websoccer, 'trainingcamp_booking_max_days_in_future', 30) * 86400;
        $hints = array();
        for ($i = 0; $i < $cellCount; $i++) {
            $start = mktime(0, 0, 0, (int) date('n', $gridStart), (int) date('j', $gridStart) + $i, (int) date('Y', $gridStart));
            if ($start <= $now || $start > $latestStart) {
                continue;
            }
            $possibleDays = $maxDays;
            foreach ($occupied as $timestamp) {
                if ($timestamp >= $start) {
                    // Buchung verlangt: kein Spiel mit start <= datum <= start + Tage * 24 h
                    $possibleDays = min($possibleDays, (int) ceil(($timestamp - $start) / 86400) - 1);
                }
            }
            if ($possibleDays >= $minDays) {
                $hints[date('Y-m-d', $start)] = $possibleDays;
            }
        }
        return $hints;
    }

    /* ---------------------------------------------------------------
     * Hilfsfunktionen
     * --------------------------------------------------------------- */

    private static function isFriendlyEnabled(WebSoccer $websoccer) {
        return class_exists('FriendlyMatchDataService') && FriendlyMatchDataService::isEnabled($websoccer);
    }

    private static function cfg(WebSoccer $websoccer, $key, $default) {
        try {
            $value = $websoccer->getConfig($key);
            return ($value === null || $value === '') ? $default : $value;
        } catch (Exception $e) {
            return $default;
        }
    }

    private static function fetchAll(DbConnection $db, $columns, $fromTable, $whereCondition, $parameters) {
        $rows = array();
        $result = $db->querySelect($columns, $fromTable, $whereCondition, $parameters, self::MAX_ROWS);
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $result->free();
        return $rows;
    }

    /**
     * @return array|null Ergebnis der Quelle oder NULL, wenn sie nicht geladen werden konnte.
     */
    private static function load($source, $callback) {
        try {
            return $callback();
        } catch (Exception $e) {
            error_log(date('Y-m-d H:i:s') . ' | ERROR | ' . self::COMPONENT . ' | ' . $source . ': '
                . $e->getMessage() . "\n" . $e->getTraceAsString());
            return null;
        }
    }
}

?>

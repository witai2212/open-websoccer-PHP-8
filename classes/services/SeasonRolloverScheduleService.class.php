<?php
/******************************************************

  Season rollover schedule helpers for OpenWebSoccer-Sim.
  CM23 Task 1002 | 24.08.2026 | Revision 2
  CM23 Spielplan 2 Saisons/Jahr | 08.12.2026 | Revision 3
    - Liga: zwei Muster (Sa/Mo bzw. So/Di), ein Spieltag komplett an einem Tag,
      Anstoßzeit pro Liga gestaffelt, Standard 23 Ligawochen (2 Spieltage pro Woche)
    - Pokale: Mi CL/Libertadores, Do EL/Sudamericana/Concacaf, Fr nationaler Pokal (gestaffelt)

******************************************************/

/**
 * Central schedule helper used by the season rollover wizard.
 */
class SeasonRolloverScheduleService {

    const MATCH_TYPE_LEAGUE = 'Ligaspiel';
    const MATCH_TYPE_CUP = 'Pokalspiel';

    const LEAGUE_KICKOFF_HOUR = 11;
    const LEAGUE_KICKOFF_MINUTE = 0;
    const CUP_KICKOFF_HOUR = 20;
    const CUP_KICKOFF_MINUTE = 0;

    // CM23 Spielplan: Ligawochen pro Saison. 23 = laengste Liga (24 Teams, 46 Spieltage)
    // mit 2 Spieltagen pro Woche -> zusammen mit Finals und Saisonwechsel 2 Saisons pro Jahr.
    // Kleinere Ligen werden auf dieselbe Laenge gestreckt.
    const DEFAULT_LEAGUE_MAX_WEEKS = 23;

    // Wochentage (ISO-8601: 1 = Mo ... 7 = So)
    const WEEKDAY_NATIONAL_CUP = 5;       // Freitag
    const WEEKDAY_CHAMPIONS_LEAGUE = 3;   // Mittwoch (auch Copa Libertadores)
    const WEEKDAY_EURO_LEAGUE = 4;        // Donnerstag (auch Copa Sudamericana, Concacaf)

    // Muster der Ligatage, als Abstand zum Freitag der Spielwoche: A = Sa/Mo, B = So/Di
    const LEAGUE_PATTERN_A = 'A';
    const LEAGUE_PATTERN_B = 'B';

    /** Anstoßzeiten (Stunde) für Ligen, auf die die Ligen verteilt werden. */
    public static function getLeagueKickoffHours() {
        return array(10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20);
    }

    /** Anstoßzeiten (Stunde) für den nationalen Pokal am Freitag. */
    public static function getNationalCupKickoffHours() {
        return array(10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21);
    }

    /** Tage innerhalb der Spielwoche (Abstand zum Freitag) für ein Muster. */
    public static function getLeaguePatternOffsets($pattern) {
        return ($pattern === self::LEAGUE_PATTERN_B) ? array(2, 4) : array(1, 3);
    }

    public static function parseGermanDate($dateString, $hour = 15, $minute = 0) {
        $dateString = trim((string) $dateString);
        $parts = explode('.', $dateString);

        if (count($parts) !== 3) {
            throw new Exception('Ungültiges Datum. Erwartetes Format: TT.MM.JJJJ.');
        }

        $day = (int) $parts[0];
        $month = (int) $parts[1];
        $year = (int) $parts[2];
        $hour = (int) $hour;
        $minute = (int) $minute;

        if (!checkdate($month, $day, $year)) {
            throw new Exception('Ungültiges Datum.');
        }

        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59) {
            throw new Exception('Ungültige Uhrzeit.');
        }

        return mktime($hour, $minute, 0, $month, $day, $year);
    }

    public static function formatGermanDate($timestamp) {
        return date('d.m.Y', (int) $timestamp);
    }

    public static function nextWeekday($timestamp, $targetWeekday, $hour, $minute) {
        $timestamp = (int) $timestamp;
        $targetWeekday = (int) $targetWeekday;

        $day = (int) date('j', $timestamp);
        $month = (int) date('n', $timestamp);
        $year = (int) date('Y', $timestamp);
        $currentWeekday = (int) date('N', $timestamp);

        $daysToAdd = ($targetWeekday - $currentWeekday + 7) % 7;

        return mktime((int) $hour, (int) $minute, 0, $month, $day + $daysToAdd, $year);
    }

    public static function nextWeekdayStrictlyAfter($timestamp, $targetWeekday, $hour, $minute) {
        $nextDay = self::addDays((int) $timestamp, 1, 0, 0);
        return self::nextWeekday($nextDay, (int) $targetWeekday, (int) $hour, (int) $minute);
    }

    public static function addDays($timestamp, $days, $hour = null, $minute = null) {
        $timestamp = (int) $timestamp;
        $hour = ($hour === null) ? (int) date('G', $timestamp) : (int) $hour;
        $minute = ($minute === null) ? (int) date('i', $timestamp) : (int) $minute;

        return mktime(
            $hour,
            $minute,
            0,
            (int) date('n', $timestamp),
            (int) date('j', $timestamp) + (int) $days,
            (int) date('Y', $timestamp)
        );
    }

    public static function getLeagueWeekdays() {
        return array(6, 7, 1, 2);
    }

    /**
     * Alle Pokaltage (Mi, Do, Fr). Wird als Ausweich-Menge genutzt, wenn ein Pokalspiel
     * nicht an seinem eigentlichen Wochentag stattfinden kann.
     */
    public static function getCupWeekdays() {
        return array(self::WEEKDAY_CHAMPIONS_LEAGUE, self::WEEKDAY_EURO_LEAGUE, self::WEEKDAY_NATIONAL_CUP);
    }

    public static function teamsHaveMatchOnDay(WebSoccer $websoccer, DbConnection $db, array $teamIds, $timestamp) {
        $teamIds = array_values(array_unique(array_filter(array_map('intval', $teamIds), function($teamId) {
            return $teamId > 0;
        })));

        if (empty($teamIds)) {
            return false;
        }

        $dayStart = mktime(0, 0, 0, (int) date('n', $timestamp), (int) date('j', $timestamp), (int) date('Y', $timestamp));
        $nextDayStart = self::addDays($dayStart, 1, 0, 0);
        $teamSql = implode(',', $teamIds);
        $prefix = $websoccer->getConfig('db_prefix');

        $result = $db->querySelect(
            'id',
            $prefix . '_spiel',
            // Task 1117b: Freundschaftsspiele blockieren keine Pflichtspieltermine (sie werden bei Kollision abgesagt).
            "datum >= %d AND datum < %d AND spieltyp <> 'Freundschaft' AND (home_verein IN (" . $teamSql . ") OR gast_verein IN (" . $teamSql . "))",
            array($dayStart, $nextDayStart),
            1
        );

        $match = $result->fetch_array();
        $result->free();

        return $match ? true : false;
    }

    public static function isConfiguredCupRoundDay(WebSoccer $websoccer, DbConnection $db, $timestamp) {
        $dayStart = mktime(0, 0, 0, (int) date('n', $timestamp), (int) date('j', $timestamp), (int) date('Y', $timestamp));
        $nextDayStart = self::addDays($dayStart, 1, 0, 0);
        $prefix = $websoccer->getConfig('db_prefix');

        $result = $db->querySelect(
            'id',
            $prefix . '_cup_round',
            "((firstround_date >= %d AND firstround_date < %d) OR (secondround_date >= %d AND secondround_date < %d))",
            array($dayStart, $nextDayStart, $dayStart, $nextDayStart),
            1
        );

        $round = $result->fetch_array();
        $result->free();

        return $round ? true : false;
    }

    public static function findAvailableTimestampForTeams(WebSoccer $websoccer, DbConnection $db, array $teamIds, $baseTimestamp, array $allowedWeekdays, array $slots, $maxDays = 90) {
        $baseTimestamp = (int) $baseTimestamp;
        $maxDays = (int) $maxDays;

        for ($offset = 0; $offset <= $maxDays; $offset++) {
            $candidateDay = self::addDays($baseTimestamp, $offset, 0, 0);
            $weekday = (int) date('N', $candidateDay);

            if (!in_array($weekday, $allowedWeekdays)) {
                continue;
            }

            if (self::teamsHaveMatchOnDay($websoccer, $db, $teamIds, $candidateDay)) {
                continue;
            }

            foreach ($slots as $slot) {
                $hour = isset($slot[0]) ? (int) $slot[0] : 15;
                $minute = isset($slot[1]) ? (int) $slot[1] : 0;

                return mktime(
                    $hour,
                    $minute,
                    0,
                    (int) date('n', $candidateDay),
                    (int) date('j', $candidateDay),
                    (int) date('Y', $candidateDay)
                );
            }
        }

        throw new Exception('Kein freier Termin für ein Spiel gefunden.');
    }

    public static function getOpenSeasonsWithoutLeagueMatches(WebSoccer $websoccer, DbConnection $db) {
        $prefix = $websoccer->getConfig('db_prefix');
        $columns = 'S.id AS season_id, S.name AS season_name, L.id AS league_id, L.name AS league_name, L.land AS league_country, L.division AS league_division';
        $fromTable = $prefix . '_saison AS S INNER JOIN ' . $prefix . '_liga AS L ON L.id = S.liga_id';
        $whereCondition = "S.beendet = '0'
            AND 0 = (
                SELECT COUNT(*)
                FROM " . $prefix . "_spiel AS M
                WHERE M.saison_id = S.id
                AND M.spieltyp = 'Ligaspiel'
            )
            ORDER BY L.land ASC, L.division ASC, L.name ASC";

        $result = $db->querySelect($columns, $fromTable, $whereCondition);
        $seasons = array();

        while ($season = $result->fetch_array()) {
            $seasons[] = $season;
        }

        $result->free();
        return $seasons;
    }

    public static function getLeagueTeamIds(WebSoccer $websoccer, DbConnection $db, $leagueId) {
        $prefix = $websoccer->getConfig('db_prefix');
        $result = $db->querySelect(
            'id',
            $prefix . '_verein',
            "liga_id = %d AND status = '1' ORDER BY id ASC",
            (int) $leagueId
        );

        $teamIds = array();
        while ($team = $result->fetch_array()) {
            $teamIds[] = (int) $team['id'];
        }

        $result->free();
        return $teamIds;
    }

    public static function getLeagueMatchdayCountForTeamCount($teamCount, $rounds = 2) {
        $teamCount = (int) $teamCount;
        $rounds = max(1, min(4, (int) $rounds));

        if ($teamCount < 2) {
            return 0;
        }

        $matchdaysPerRound = ($teamCount % 2 === 0) ? ($teamCount - 1) : $teamCount;
        return $matchdaysPerRound * $rounds;
    }

    /**
     * CM23 Punkt 18: Liest die maximale Saisonlaenge aus den Saisonwechsel-Optionen.
     * Aeltere gespeicherte Laeufe ohne diese Option nutzen den Standardwert.
     */
    public static function getMaxWeeksFromOptions(array $options) {
        return isset($options['league_max_weeks']) ? (int) $options['league_max_weeks'] : self::DEFAULT_LEAGUE_MAX_WEEKS;
    }

    /**
     * CM23 Punkt 18 / Spielplan 2 Saisons: Anzahl Ligawochen der Saison.
     * Ohne Deckel (maxWeeks < 1) oder wenn alle Ligen hineinpassen, eine Woche pro Spieltag.
     * Sonst gedeckelt; hoechstens 2 Spieltage pro Woche (maxMatchdays <= 2 * maxWeeks).
     */
    public static function getSeasonWeekCount($maxMatchdays, $maxWeeks = self::DEFAULT_LEAGUE_MAX_WEEKS) {
        $maxMatchdays = (int) $maxMatchdays;
        $maxWeeks = (int) $maxWeeks;

        if ($maxWeeks < 1 || $maxMatchdays <= $maxWeeks) {
            return $maxMatchdays;
        }

        if ($maxMatchdays > 2 * $maxWeeks) {
            throw new Exception(
                'Saisonlänge zu kurz: ' . $maxMatchdays . ' Spieltage passen auch mit 2 Spieltagen pro Woche nicht in '
                . $maxWeeks . ' Wochen (höchstens ' . (2 * $maxWeeks) . ' Spieltage). Bitte "Ligawochen" erhöhen.'
            );
        }

        return $maxWeeks;
    }

    /**
     * Spielplan 2 Saisons: Platz eines Spieltags im Raster der Saison.
     * Jede Woche hat zwei Plätze (erster und zweiter Ligatag des Musters).
     * Die Spieltage werden gleichmäßig verteilt; der erste liegt auf Platz 0, der letzte auf dem letzten Platz,
     * damit alle Ligen in derselben Woche enden. Da nie mehr Spieltage als Plätze existieren,
     * bekommt jeder Spieltag einen eigenen Platz.
     */
    public static function getMatchdaySlotIndex($matchdayIndex, $matchdayCount, $seasonWeeks) {
        $slotCount = 2 * max(1, (int) $seasonWeeks);
        $matchdayCount = (int) $matchdayCount;
        if ($matchdayCount <= 1) {
            return $slotCount - 1;
        }
        return (int) round((int) $matchdayIndex * ($slotCount - 1) / ($matchdayCount - 1));
    }

    /**
     * Spielplan 2 Saisons: Termin (Datum + Anstoßzeit der Liga) eines Spieltags.
     *
     * @param array $leagueSlot array('pattern' => 'A'|'B', 'hour' => int, 'minute' => int)
     */
    public static function getLeagueMatchdayTimestamp($firstLeagueFridayTimestamp, $matchdayIndex, $matchdayCount, $seasonWeeks, array $leagueSlot) {
        $slotIndex = self::getMatchdaySlotIndex($matchdayIndex, $matchdayCount, $seasonWeeks);
        $week = (int) floor($slotIndex / 2);
        $offsets = self::getLeaguePatternOffsets(isset($leagueSlot['pattern']) ? $leagueSlot['pattern'] : self::LEAGUE_PATTERN_A);
        $hour = isset($leagueSlot['hour']) ? (int) $leagueSlot['hour'] : self::LEAGUE_KICKOFF_HOUR;
        $minute = isset($leagueSlot['minute']) ? (int) $leagueSlot['minute'] : self::LEAGUE_KICKOFF_MINUTE;
        return self::addDays((int) $firstLeagueFridayTimestamp, $week * 7 + $offsets[$slotIndex % 2], $hour, $minute);
    }

    /**
     * Spielplan 2 Saisons: verteilt die Ligen auf die Muster (Sa/Mo bzw. So/Di) und auf Anstoßzeiten,
     * so dass pro Tag und pro Stunde etwa gleich viele Spiele angesetzt sind.
     * Deterministisch (gleiche Eingabe -> gleicher Plan), damit der stapelweise Saisonwechsel
     * in jedem Request denselben Plan erhält.
     *
     * @param array $leagues Liste von array('league_id' => int, 'team_count' => int)
     * @return array league_id (string) => array('pattern', 'hour', 'minute')
     */
    public static function buildLeagueSlotPlan(array $leagues) {
        $items = array();
        foreach ($leagues as $league) {
            $leagueId = (int) $league['league_id'];
            if ($leagueId < 1) {
                continue;
            }
            $items[] = array('league_id' => $leagueId, 'matches' => (int) floor(max(0, (int) $league['team_count']) / 2));
        }
        usort($items, function ($a, $b) {
            if ($a['matches'] != $b['matches']) {
                return ($a['matches'] > $b['matches']) ? -1 : 1;
            }
            return $a['league_id'] - $b['league_id'];
        });

        $hours = self::getLeagueKickoffHours();
        $patternLoad = array(self::LEAGUE_PATTERN_A => 0, self::LEAGUE_PATTERN_B => 0);
        $hourLoad = array(self::LEAGUE_PATTERN_A => array(), self::LEAGUE_PATTERN_B => array());
        foreach ($hours as $hour) {
            $hourLoad[self::LEAGUE_PATTERN_A][$hour] = 0;
            $hourLoad[self::LEAGUE_PATTERN_B][$hour] = 0;
        }

        $plan = array();
        foreach ($items as $item) {
            $pattern = ($patternLoad[self::LEAGUE_PATTERN_B] < $patternLoad[self::LEAGUE_PATTERN_A]) ? self::LEAGUE_PATTERN_B : self::LEAGUE_PATTERN_A;
            $bestHour = $hours[0];
            foreach ($hours as $hour) {
                if ($hourLoad[$pattern][$hour] < $hourLoad[$pattern][$bestHour]) {
                    $bestHour = $hour;
                }
            }
            $patternLoad[$pattern] += $item['matches'];
            $hourLoad[$pattern][$bestHour] += $item['matches'];
            $plan[(string) $item['league_id']] = array('pattern' => $pattern, 'hour' => $bestHour, 'minute' => 0);
        }
        return $plan;
    }

    /**
     * Spielplan 2 Saisons: verteilt die nationalen Pokale auf Anstoßzeiten am Freitag.
     *
     * @param array $cups Liste von array('name' => string, 'teams' => int)
     * @return array name => hour
     */
    public static function buildNationalCupKickoffPlan(array $cups) {
        usort($cups, function ($a, $b) {
            if ((int) $a['teams'] != (int) $b['teams']) {
                return ((int) $a['teams'] > (int) $b['teams']) ? -1 : 1;
            }
            return strcmp((string) $a['name'], (string) $b['name']);
        });
        $hours = self::getNationalCupKickoffHours();
        $load = array();
        $count = array();
        foreach ($hours as $hour) {
            $load[$hour] = 0;
            $count[$hour] = 0;
        }
        $plan = array();
        foreach ($cups as $cup) {
            // Pokale mit Spielen: geringste Last, bei Gleichstand wenigste Pokale.
            // Pokale ohne aktuell angesetzte Spiele (nächste Runde noch nicht ausgelost): reihum auf die Stunden
            // mit den wenigsten Pokalen, damit ihre späteren Runden nicht alle zur selben Zeit beginnen.
            $withoutMatches = ((int) $cup['teams'] <= 0);
            $bestHour = $hours[0];
            foreach ($hours as $hour) {
                if ($withoutMatches) {
                    $better = ($count[$hour] < $count[$bestHour]) || ($count[$hour] == $count[$bestHour] && $load[$hour] < $load[$bestHour]);
                } else {
                    $better = ($load[$hour] < $load[$bestHour]) || ($load[$hour] == $load[$bestHour] && $count[$hour] < $count[$bestHour]);
                }
                if ($better) {
                    $bestHour = $hour;
                }
            }
            $load[$bestHour] += (int) floor((int) $cup['teams'] / 2);
            $count[$bestHour]++;
            $plan[(string) $cup['name']] = $bestHour;
        }
        return $plan;
    }

    /**
     * Spielplan 2 Saisons: Plan für die gegebenen Liga-Saisons (liest die Teamzahl aus der DB).
     */
    public static function getLeagueSlotPlanForSeasons(WebSoccer $websoccer, DbConnection $db, array $seasons) {
        $leagues = array();
        foreach ($seasons as $season) {
            $leagueId = (int) $season['league_id'];
            $teamCount = isset($season['team_count']) ? (int) $season['team_count'] : count(self::getLeagueTeamIds($websoccer, $db, $leagueId));
            $leagues[] = array('league_id' => $leagueId, 'team_count' => $teamCount);
        }
        return self::buildLeagueSlotPlan($leagues);
    }

    /**
     * Spielplan 2 Saisons: Ligatermine liegen auf Sa–Di, Pokale auf Mi–Fr. Hat ein Team an dem Tag
     * trotzdem schon ein Pflichtspiel (z. B. von Hand angelegt), wird abgebrochen statt doppelt angesetzt.
     */
    public static function assertLeagueMatchDayFree(WebSoccer $websoccer, DbConnection $db, $leagueId, $matchdayNumber, array $teamIds, $timestamp) {
        if (self::teamsHaveMatchOnDay($websoccer, $db, $teamIds, $timestamp)) {
            throw new Exception('Liga ' . (int) $leagueId . ', Spieltag ' . (int) $matchdayNumber . ': Team '
                . implode('/', array_map('intval', $teamIds)) . ' hat am ' . self::formatGermanDate($timestamp)
                . ' bereits ein Pflichtspiel.');
        }
    }

    /**
     * CM23 Punkt 18: Spielwoche (0-basiert) eines Spieltags, gleichmaessig ueber die Saison verteilt.
     */
    public static function getMatchdayWeekIndex($matchdayIndex, $matchdayCount, $seasonWeeks) {
        $matchdayIndex = (int) $matchdayIndex;
        $matchdayCount = (int) $matchdayCount;
        $seasonWeeks = (int) $seasonWeeks;

        if ($matchdayCount <= 1 || $seasonWeeks <= 1) {
            return max(0, $seasonWeeks - 1);
        }

        return (int) round($matchdayIndex * ($seasonWeeks - 1) / ($matchdayCount - 1));
    }

    /**
     * CM23 Punkt 18: Erlaubte Tage innerhalb der Spielwoche (0 = Fr, 1 = Sa, 2 = So, 3 = Mo, 4 = Di).
     * Englische Woche: erster Spieltag Fr/Sa, zweiter Mo/Di, damit immer mindestens ein Ruhetag dazwischen liegt.
     */
    public static function getMatchdayAllowedOffsets($matchdayIndex, $matchdayCount, $seasonWeeks) {
        $week = self::getMatchdayWeekIndex($matchdayIndex, $matchdayCount, $seasonWeeks);

        if ($matchdayIndex > 0 && self::getMatchdayWeekIndex($matchdayIndex - 1, $matchdayCount, $seasonWeeks) === $week) {
            return array(3, 4);
        }

        if ($matchdayIndex < $matchdayCount - 1 && self::getMatchdayWeekIndex($matchdayIndex + 1, $matchdayCount, $seasonWeeks) === $week) {
            return array(0, 1);
        }

        return array(0, 1, 2, 3, 4);
    }

    /**
     * CM23 Punkt 18: Reihenfolge der zu probierenden Tage, beginnend beim bevorzugten erlaubten Tag.
     */
    public static function rotateAllowedOffsets(array $allowedOffsets, $preferredIndex) {
        $allowedOffsets = array_values($allowedOffsets);
        $count = count($allowedOffsets);
        $ordered = array();

        for ($step = 0; $step < $count; $step++) {
            $ordered[] = (int) $allowedOffsets[((int) $preferredIndex + $step) % $count];
        }

        return $ordered;
    }

    public static function calculateCommonLeagueEndTimestamp(WebSoccer $websoccer, DbConnection $db, $firstLeagueFridayTimestamp, $rounds = 2, $maxWeeks = self::DEFAULT_LEAGUE_MAX_WEEKS) {
        $firstLeagueFridayTimestamp = self::nextWeekday(
            (int) $firstLeagueFridayTimestamp,
            5,
            self::LEAGUE_KICKOFF_HOUR,
            self::LEAGUE_KICKOFF_MINUTE
        );
        $rounds = max(1, min(4, (int) $rounds));

        $maxMatchdays = 0;
        $seasons = self::getOpenSeasonsWithoutLeagueMatches($websoccer, $db);

        foreach ($seasons as $season) {
            $teamIds = self::getLeagueTeamIds($websoccer, $db, (int) $season['league_id']);
            $matchdays = self::getLeagueMatchdayCountForTeamCount(count($teamIds), $rounds);
            if ($matchdays > $maxMatchdays) {
                $maxMatchdays = $matchdays;
            }
        }

        if ($maxMatchdays < 1) {
            return self::addDays($firstLeagueFridayTimestamp, 4, self::LEAGUE_KICKOFF_HOUR, self::LEAGUE_KICKOFF_MINUTE);
        }

        $seasonWeeks = self::getSeasonWeekCount($maxMatchdays, $maxWeeks);

        $lastMatchweekFriday = self::addDays(
            $firstLeagueFridayTimestamp,
            ($seasonWeeks - 1) * 7,
            self::LEAGUE_KICKOFF_HOUR,
            self::LEAGUE_KICKOFF_MINUTE
        );

        return self::addDays(
            $lastMatchweekFriday,
            4,
            self::LEAGUE_KICKOFF_HOUR,
            self::LEAGUE_KICKOFF_MINUTE
        );
    }

    public static function getNationalCupFinalTimestamp($commonLeagueEndTimestamp) {
        // Spielplan 2 Saisons: Finale am Freitag nach dem letzten Ligatag
        return self::nextWeekdayStrictlyAfter(
            (int) $commonLeagueEndTimestamp,
            self::WEEKDAY_NATIONAL_CUP,
            self::CUP_KICKOFF_HOUR,
            self::CUP_KICKOFF_MINUTE
        );
    }

    public static function getInternationalCupFinalTimestamp($nationalCupFinalTimestamp, $targetWeekday = 4) {
        $targetWeekday = (int) $targetWeekday;

        if (!in_array($targetWeekday, self::getCupWeekdays(), true)) {
            throw new Exception('Ungültiger Wochentag für internationales Pokalfinale.');
        }

        $oneWeekLater = self::addDays((int) $nationalCupFinalTimestamp, 7, 0, 0);

        return self::nextWeekday(
            $oneWeekLater,
            $targetWeekday,
            self::CUP_KICKOFF_HOUR,
            self::CUP_KICKOFF_MINUTE
        );
    }

    /**
     * @param array|null $allowedWeekdays Wochentage des Wettbewerbs (Spielplan 2 Saisons), Standard: alle Pokaltage
     * @param int|null $kickoffHour Anstoßzeit, Standard CUP_KICKOFF_HOUR
     */
    public static function buildEvenlyDistributedCupRoundDates($startTimestamp, $finalTimestamp, $roundCount, array $blackoutTimestamps = array(), $allowedWeekdays = null, $kickoffHour = null, $kickoffMinute = null) {
        $kickoffHour = ($kickoffHour === null) ? self::CUP_KICKOFF_HOUR : (int) $kickoffHour;
        $kickoffMinute = ($kickoffMinute === null) ? self::CUP_KICKOFF_MINUTE : (int) $kickoffMinute;
        $roundCount = (int) $roundCount;
        if ($roundCount < 1) {
            return array();
        }

        $startTimestamp = (int) $startTimestamp;
        $finalTimestamp = (int) $finalTimestamp;

        if ($finalTimestamp <= $startTimestamp) {
            throw new Exception('Pokal-Finaltermin muss nach dem Pokalstart liegen.');
        }

        $blackoutDays = array();
        foreach ($blackoutTimestamps as $blackoutTimestamp) {
            $blackoutDays[date('Y-m-d', (int) $blackoutTimestamp)] = true;
        }

        $allowedWeekdays = (is_array($allowedWeekdays) && count($allowedWeekdays)) ? array_map('intval', $allowedWeekdays) : self::getCupWeekdays();
        $candidates = array();
        $cursor = mktime(
            $kickoffHour,
            $kickoffMinute,
            0,
            (int) date('n', $startTimestamp),
            (int) date('j', $startTimestamp),
            (int) date('Y', $startTimestamp)
        );

        if ($cursor < $startTimestamp) {
            $cursor = self::addDays($cursor, 1, $kickoffHour, $kickoffMinute);
        }

        while ($cursor <= $finalTimestamp) {
            $weekday = (int) date('N', $cursor);
            $dayKey = date('Y-m-d', $cursor);

            if (in_array($weekday, $allowedWeekdays, true) && !isset($blackoutDays[$dayKey])) {
                $candidates[] = $cursor;
            }

            $cursor = self::addDays($cursor, 1, $kickoffHour, $kickoffMinute);
        }

        $finalDayKey = date('Y-m-d', $finalTimestamp);
        if (
            in_array((int) date('N', $finalTimestamp), $allowedWeekdays, true)
            && !isset($blackoutDays[$finalDayKey])
        ) {
            $normalizedFinal = mktime(
                $kickoffHour,
                $kickoffMinute,
                0,
                (int) date('n', $finalTimestamp),
                (int) date('j', $finalTimestamp),
                (int) date('Y', $finalTimestamp)
            );

            if (empty($candidates) || end($candidates) !== $normalizedFinal) {
                $candidates[] = $normalizedFinal;
            }
        }

        $candidates = array_values(array_unique($candidates));
        sort($candidates, SORT_NUMERIC);

        if (count($candidates) < $roundCount) {
            throw new Exception('Nicht genug Pokaltermine zwischen Start und Finale verfügbar.');
        }

        if ($roundCount === 1) {
            return array($candidates[count($candidates) - 1]);
        }

        $selected = array();
        $candidateCount = count($candidates);
        $previousIndex = -1;

        for ($roundIndex = 0; $roundIndex < $roundCount; $roundIndex++) {
            if ($roundIndex === $roundCount - 1) {
                $candidateIndex = $candidateCount - 1;
            } else {
                $candidateIndex = (int) round(
                    $roundIndex * ($candidateCount - 1) / ($roundCount - 1)
                );

                $minimumIndex = $previousIndex + 1;
                $maximumIndex = $candidateCount - ($roundCount - $roundIndex);

                if ($candidateIndex < $minimumIndex) {
                    $candidateIndex = $minimumIndex;
                }
                if ($candidateIndex > $maximumIndex) {
                    $candidateIndex = $maximumIndex;
                }
            }

            $selected[] = $candidates[$candidateIndex];
            $previousIndex = $candidateIndex;
        }

        return $selected;
    }

    private static function createFullLeagueSchedule(array $teamIds, $rounds) {
        $baseSchedule = array_values(ScheduleGenerator::createRoundRobinSchedule($teamIds));
        if (empty($baseSchedule)) {
            return array();
        }

        $fullSchedule = array();

        for ($round = 1; $round <= $rounds; $round++) {
            foreach ($baseSchedule as $matchesOfMatchday) {
                $matchesForThisMatchday = array();

                foreach ($matchesOfMatchday as $match) {
                    if (!isset($match[0], $match[1])) {
                        continue;
                    }

                    $matchesForThisMatchday[] = ($round % 2 === 1)
                        ? array((int) $match[0], (int) $match[1])
                        : array((int) $match[1], (int) $match[0]);
                }

                $fullSchedule[] = $matchesForThisMatchday;
            }
        }

        return $fullSchedule;
    }

    public static function generateLeagueSchedulesForOpenSeasons(WebSoccer $websoccer, DbConnection $db, $firstLeagueFridayTimestamp, $rounds = 2, $maxWeeks = self::DEFAULT_LEAGUE_MAX_WEEKS) {
        $prefix = $websoccer->getConfig('db_prefix');
        $firstLeagueFridayTimestamp = self::nextWeekday(
            (int) $firstLeagueFridayTimestamp,
            5,
            self::LEAGUE_KICKOFF_HOUR,
            self::LEAGUE_KICKOFF_MINUTE
        );
        $rounds = max(1, min(4, (int) $rounds));

        $openSeasons = self::getOpenSeasonsWithoutLeagueMatches($websoccer, $db);
        $preparedSeasons = array();
        $skippedSeasons = array();
        $maxMatchdays = 0;

        foreach ($openSeasons as $season) {
            $teamIds = self::getLeagueTeamIds($websoccer, $db, (int) $season['league_id']);

            if (count($teamIds) < 2) {
                $skippedSeasons[] = array(
                    'season' => $season,
                    'reason' => 'Nicht genug aktive Teams.'
                );
                continue;
            }

            $fullSchedule = self::createFullLeagueSchedule($teamIds, $rounds);
            if (empty($fullSchedule)) {
                $skippedSeasons[] = array(
                    'season' => $season,
                    'reason' => 'Spielplan konnte nicht erzeugt werden.'
                );
                continue;
            }

            $matchdayCount = count($fullSchedule);
            if ($matchdayCount > $maxMatchdays) {
                $maxMatchdays = $matchdayCount;
            }

            $preparedSeasons[] = array(
                'season' => $season,
                'schedule' => $fullSchedule,
                'matchday_count' => $matchdayCount,
                'team_count' => count($teamIds)
            );
        }

        $createdMatches = 0;
        $processedSeasons = array();
        $seasonWeeks = self::getSeasonWeekCount($maxMatchdays, $maxWeeks);

        // Spielplan 2 Saisons: Muster (Sa/Mo bzw. So/Di) und Anstoßzeit je Liga
        $planInput = array();
        foreach ($preparedSeasons as $preparedSeason) {
            $planInput[] = array('league_id' => (int) $preparedSeason['season']['league_id'], 'team_count' => (int) $preparedSeason['team_count']);
        }
        $slotPlan = self::buildLeagueSlotPlan($planInput);

        foreach ($preparedSeasons as $preparedSeason) {
            $season = $preparedSeason['season'];
            $fullSchedule = $preparedSeason['schedule'];
            $matchdayCount = (int) $preparedSeason['matchday_count'];
            $leagueId = (int) $season['league_id'];
            $seasonId = (int) $season['season_id'];

            $leagueSlot = isset($slotPlan[(string) $leagueId]) ? $slotPlan[(string) $leagueId] : array('pattern' => self::LEAGUE_PATTERN_A, 'hour' => self::LEAGUE_KICKOFF_HOUR, 'minute' => self::LEAGUE_KICKOFF_MINUTE);

            foreach ($fullSchedule as $matchdayIndex => $matches) {
                $matchdayNumber = $matchdayIndex + 1;

                // Spielplan 2 Saisons: der ganze Spieltag an einem Tag zur Anstoßzeit der Liga
                $timestamp = self::getLeagueMatchdayTimestamp($firstLeagueFridayTimestamp, $matchdayIndex, $matchdayCount, $seasonWeeks, $leagueSlot);

                foreach ($matches as $matchIndex => $match) {
                    $homeTeam = (int) $match[0];
                    $guestTeam = (int) $match[1];

                    self::assertLeagueMatchDayFree($websoccer, $db, $leagueId, $matchdayNumber, array($homeTeam, $guestTeam), $timestamp);

                    $db->queryInsert(
                        array(
                            'spieltyp' => self::MATCH_TYPE_LEAGUE,
                            'liga_id' => $leagueId,
                            'saison_id' => $seasonId,
                            'spieltag' => $matchdayNumber,
                            'home_verein' => $homeTeam,
                            'gast_verein' => $guestTeam,
                            'datum' => $timestamp
                        ),
                        $prefix . '_spiel'
                    );

                    $createdMatches++;
                }
            }

            $processedSeasons[] = $season;
        }

        $commonLeagueEnd = ($maxMatchdays > 0)
            ? self::addDays(
                $firstLeagueFridayTimestamp,
                (($seasonWeeks - 1) * 7) + 4,
                self::LEAGUE_KICKOFF_HOUR,
                self::LEAGUE_KICKOFF_MINUTE
            )
            : self::addDays(
                $firstLeagueFridayTimestamp,
                4,
                self::LEAGUE_KICKOFF_HOUR,
                self::LEAGUE_KICKOFF_MINUTE
            );

        return array(
            'processed_seasons' => $processedSeasons,
            'skipped_seasons' => $skippedSeasons,
            'created_matches' => $createdMatches,
            'maximum_matchdays' => $maxMatchdays,
            'season_weeks' => $seasonWeeks,
            'league_slot_plan' => $slotPlan,
            'common_league_end' => self::formatGermanDate($commonLeagueEnd) . ' 11:00'
        );
    }
}
?>
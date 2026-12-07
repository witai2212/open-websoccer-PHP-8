<?php
/******************************************************

  CM23 Task 1206 | CPU-Wirtschaft Phase 1 (Schattenmodus)

  - Vereinsgroesse, Reputation, Strategie und Startkapital der CPU-Vereine
  - Schattenbuchungen: Im Modus "shadow" werden Buchungen, die fuer CPU-Vereine
    heute verworfen werden (no_transactions_for_teams_without_user), in
    cm23_cpu_konto_shadow geschrieben. Das echte Konto bleibt unveraendert.
  - Auswertung fuer die Admin-Seite "CPU-Wirtschaft"

******************************************************/

class ComputerEconomyDataService {

    const STRATEGY_TRAINING = 'ausbildung';
    const STRATEGY_ESTABLISHED = 'etabliert';
    const STRATEGY_ATTACK = 'angriff';
    const STRATEGY_SAVING = 'sparkurs';

    private static $_schemaChecked = FALSE;

    // ---------------------------------------------------------------- config

    public static function getMode(WebSoccer $websoccer) {
        global $conf;
        $mode = isset($conf['cpu_economy_mode']) ? strtolower(trim($conf['cpu_economy_mode'])) : 'off';
        return in_array($mode, array('off', 'shadow', 'live')) ? $mode : 'off';
    }

    public static function cfgInt(WebSoccer $websoccer, $name, $default) {
        global $conf;
        if (isset($conf[$name]) && strlen(trim((string) $conf[$name]))) {
            return (int) $conf[$name];
        }
        return (int) $default;
    }

    public static function getLeagueFactor($division) {
        $division = (int) $division;
        if ($division <= 1) {
            return 1.0;
        }
        if ($division == 2) {
            return 0.7;
        }
        if ($division == 3) {
            return 0.5;
        }
        return 0.35;
    }

    public static function getTvMoneyPerMatch(WebSoccer $websoccer, $division) {
        $division = max(1, min(4, (int) $division));
        $defaults = array(1 => 800000, 2 => 400000, 3 => 200000, 4 => 100000);
        return self::cfgInt($websoccer, 'tv_money_per_matchday_division_' . $division, $defaults[$division]);
    }

    private static function prefix(WebSoccer $websoccer) {
        return $websoccer->getConfig('db_prefix');
    }

    // ---------------------------------------------------------------- schema

    public static function ensureSchema(WebSoccer $websoccer, DbConnection $db) {
        if (self::$_schemaChecked) {
            return;
        }
        $p = self::prefix($websoccer);
        $db->executeQuery("CREATE TABLE IF NOT EXISTS {$p}_cpu_konto_shadow (
            id INT(10) NOT NULL AUTO_INCREMENT,
            verein_id INT(10) NOT NULL,
            absender VARCHAR(150) DEFAULT NULL,
            betrag INT(10) NOT NULL,
            datum INT(11) NOT NULL,
            verwendung VARCHAR(200) DEFAULT NULL,
            PRIMARY KEY (id),
            KEY verein_datum (verein_id, datum),
            KEY verwendung (verwendung)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->executeQuery("CREATE TABLE IF NOT EXISTS {$p}_cpu_shadow_account (
            verein_id INT(10) NOT NULL,
            start_balance BIGINT(20) NOT NULL DEFAULT 0,
            balance BIGINT(20) NOT NULL DEFAULT 0,
            club_size TINYINT(3) NOT NULL DEFAULT 0,
            reputation TINYINT(3) NOT NULL DEFAULT 0,
            league_factor DECIMAL(4,2) NOT NULL DEFAULT 1.00,
            reputation_factor DECIMAL(4,2) NOT NULL DEFAULT 1.00,
            strategy VARCHAR(16) NOT NULL DEFAULT 'etabliert',
            salary_per_match INT(10) NOT NULL DEFAULT 0,
            started_at INT(11) NOT NULL DEFAULT 0,
            updated_at INT(11) NOT NULL DEFAULT 0,
            PRIMARY KEY (verein_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->executeQuery("CREATE TABLE IF NOT EXISTS {$p}_cpu_economy_log (
            id INT(10) NOT NULL AUTO_INCREMENT,
            event VARCHAR(32) NOT NULL,
            created_at INT(11) NOT NULL,
            admin_id INT(10) NOT NULL DEFAULT 0,
            data TEXT DEFAULT NULL,
            PRIMARY KEY (id),
            KEY event (event)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        self::$_schemaChecked = TRUE;
    }

    public static function hasClubColumns(WebSoccer $websoccer, DbConnection $db) {
        $result = $db->executeQuery("SHOW COLUMNS FROM " . self::prefix($websoccer) . "_verein LIKE 'cpu_club_size'");
        $exists = ($result && $result->num_rows > 0);
        if ($result) {
            $result->free();
        }
        return $exists;
    }

    // ---------------------------------------------------------------- shadow bookings

    /**
     * Called from BankAccountDataService::createTransaction() for a club without manager
     * whose booking is discarded. Never throws: a shadow booking must not break the game.
     */
    public static function recordShadowTransaction(WebSoccer $websoccer, DbConnection $db, $teamId, $amount, $subject, $sender) {
        if (self::getMode($websoccer) != 'shadow') {
            return FALSE;
        }
        try {
            self::ensureSchema($websoccer, $db);
            $p = self::prefix($websoccer);
            $now = (int) $websoccer->getNowAsTimestamp();
            $db->executeQuery("UPDATE {$p}_cpu_shadow_account SET balance = balance + " . (int) $amount
                . ", updated_at = " . $now . " WHERE verein_id = " . (int) $teamId);
            if ((int) $db->connection->affected_rows !== 1) {
                return FALSE; // club not part of the shadow run (e.g. national team, not initialised)
            }
            $db->queryInsert(array(
                'verein_id' => (int) $teamId,
                'absender' => substr((string) $sender, 0, 150),
                'betrag' => (int) $amount,
                'datum' => $now,
                'verwendung' => substr((string) $subject, 0, 200)
            ), $p . '_cpu_konto_shadow');
            return TRUE;
        } catch (Exception $e) {
            return FALSE;
        }
    }

    // ---------------------------------------------------------------- profiles

    /**
     * Rank based percentile 0..100 (ties share their average rank).
     */
    private static function percentiles(array $values) {
        $n = count($values);
        if ($n == 0) {
            return array();
        }
        asort($values);
        $keys = array_keys($values);
        $result = array();
        $i = 0;
        while ($i < $n) {
            $j = $i;
            while ($j + 1 < $n && $values[$keys[$j + 1]] == $values[$keys[$i]]) {
                $j++;
            }
            $avgRank = ($i + $j) / 2;
            $pct = ($n > 1) ? ($avgRank / ($n - 1)) * 100 : 50;
            for ($k = $i; $k <= $j; $k++) {
                $result[$keys[$k]] = $pct;
            }
            $i = $j + 1;
        }
        return $result;
    }

    /**
     * Size, reputation, strategy and start capital for all active clubs.
     * Percentiles are measured against all clubs (CPU and human), stored only for CPU clubs.
     */
    public static function computeProfiles(WebSoccer $websoccer, DbConnection $db) {
        $p = self::prefix($websoccer);
        $clubs = array();
        $result = $db->executeQuery("SELECT T.id, T.name, T.liga_id, T.user_id, T.strength, T.fan_mood, T.superclub,
                T.highscore, T.meisterschaften, COALESCE(T.pokale, 0) AS pokale, T.finanz_budget,
                COALESCE(L.division, 4) AS division,
                (COALESCE(S.p_steh,0) + COALESCE(S.p_sitz,0) + COALESCE(S.p_haupt_steh,0) + COALESCE(S.p_haupt_sitz,0) + COALESCE(S.p_vip,0)) AS capacity
            FROM {$p}_verein AS T
            LEFT JOIN {$p}_stadion AS S ON S.id = T.stadion_id
            LEFT JOIN {$p}_liga AS L ON L.id = T.liga_id
            WHERE T.nationalteam = '0' AND T.status = '1'");
        while ($row = $result->fetch_array()) {
            $clubs[(int) $row['id']] = $row;
        }
        $result->free();
        if (empty($clubs)) {
            return array();
        }

        $salaries = array();
        $result = $db->executeQuery("SELECT verein_id, COALESCE(SUM(vertrag_gehalt), 0) AS salary
            FROM {$p}_spieler WHERE verein_id > 0 AND status = '1' GROUP BY verein_id");
        while ($row = $result->fetch_array()) {
            $salaries[(int) $row['verein_id']] = (int) $row['salary'];
        }
        $result->free();

        // league level = percentile of the league's average team strength
        $leagueSum = array();
        $leagueCount = array();
        foreach ($clubs as $club) {
            $l = (int) $club['liga_id'];
            $leagueSum[$l] = (isset($leagueSum[$l]) ? $leagueSum[$l] : 0) + (int) $club['strength'];
            $leagueCount[$l] = (isset($leagueCount[$l]) ? $leagueCount[$l] : 0) + 1;
        }
        $leagueAvg = array();
        foreach ($leagueSum as $l => $sum) {
            $leagueAvg[$l] = $sum / max(1, $leagueCount[$l]);
        }
        $leaguePct = self::percentiles($leagueAvg);

        $capacity = array();
        $strength = array();
        $titles = array();
        foreach ($clubs as $id => $club) {
            $capacity[$id] = (int) $club['capacity'];
            $strength[$id] = (int) $club['strength'];
            $titles[$id] = (int) $club['meisterschaften'] * 100 + (int) $club['pokale'] * 50 + (int) $club['highscore'];
        }
        $capPct = self::percentiles($capacity);
        $strPct = self::percentiles($strength);
        $titlePct = self::percentiles($titles);

        $salaryMatches = self::cfgInt($websoccer, 'cpu_startcapital_salary_matches', 15);
        $base = self::cfgInt($websoccer, 'cpu_startcapital_base', 20000000);
        $superBonus = self::cfgInt($websoccer, 'cpu_startcapital_superclub_bonus', 25000000);

        $profiles = array();
        foreach ($clubs as $id => $club) {
            $isSuper = ((int) $club['superclub'] == 1);
            $success = 0.5 * $strPct[$id] + 0.5 * $titlePct[$id];
            $size = 0.30 * $capPct[$id]
                + 0.25 * (isset($leaguePct[(int) $club['liga_id']]) ? $leaguePct[(int) $club['liga_id']] : 0)
                + 0.20 * $success
                + 0.15 * max(0, min(100, (int) $club['fan_mood']))
                + 0.10 * ($isSuper ? 100 : 0);
            $size = (int) round(max(0, min(100, $size)));

            $reputation = (int) round(0.6 * $strPct[$id] + 0.4 * $titlePct[$id]);
            $repFactor = round(0.8 + 0.4 * $reputation / 100, 2);
            $leagueFactor = self::getLeagueFactor($club['division']);
            $salary = isset($salaries[$id]) ? $salaries[$id] : 0;

            $start = ($salaryMatches * $salary + $base * $size / 100) * $leagueFactor * $repFactor;
            if ($isSuper) {
                $start += $superBonus;
            }
            $start = (int) (round($start / 100000) * 100000);

            if ($size >= 70) {
                $strategy = self::STRATEGY_ATTACK;
            } elseif ($size >= 35) {
                $strategy = self::STRATEGY_ESTABLISHED;
            } else {
                $strategy = self::STRATEGY_TRAINING;
            }

            $profiles[$id] = array(
                'team_id' => $id,
                'name' => $club['name'],
                'is_cpu' => ((int) $club['user_id'] <= 0),
                'division' => (int) $club['division'],
                'superclub' => $isSuper,
                'capacity' => (int) $club['capacity'],
                'club_size' => $size,
                'reputation' => $reputation,
                'reputation_factor' => $repFactor,
                'league_factor' => $leagueFactor,
                'salary_per_match' => $salary,
                'start_capital' => $start,
                'strategy' => $strategy,
                'budget' => (int) $club['finanz_budget']
            );
        }
        return $profiles;
    }

    /**
     * (Re)starts the shadow run: stores size/strategy on the CPU clubs, sets every shadow
     * account to its start capital and empties the shadow ledger.
     */
    public static function initializeShadow(WebSoccer $websoccer, DbConnection $db) {
        if (!self::hasClubColumns($websoccer, $db)) {
            throw new Exception('Die neuen Felder in cm23_verein fehlen. Bitte zuerst sql/task1206_1_schema.sql ausführen.');
        }
        self::ensureSchema($websoccer, $db);
        $p = self::prefix($websoccer);
        $now = (int) $websoccer->getNowAsTimestamp();
        $profiles = self::computeProfiles($websoccer, $db);

        $db->beginTransaction();
        try {
            $db->executeQuery("DELETE FROM {$p}_cpu_konto_shadow");
            $db->executeQuery("DELETE FROM {$p}_cpu_shadow_account");
            $count = 0;
            $sum = 0;
            foreach ($profiles as $id => $profile) {
                if (!$profile['is_cpu']) {
                    // CM23 Task 1207: Groesse auch fuer User-Vereine (Anteil am TV-Geld)
                    $db->queryUpdate(array('cpu_club_size' => $profile['club_size']), $p . '_verein', 'id = %d', $id);
                    continue;
                }
                $db->queryUpdate(array(
                    'cpu_club_size' => $profile['club_size'],
                    'cpu_strategy' => $profile['strategy']
                ), $p . '_verein', 'id = %d', $id);
                $db->queryInsert(array(
                    'verein_id' => $id,
                    'start_balance' => $profile['start_capital'],
                    'balance' => $profile['start_capital'],
                    'club_size' => $profile['club_size'],
                    'reputation' => $profile['reputation'],
                    'league_factor' => $profile['league_factor'],
                    'reputation_factor' => $profile['reputation_factor'],
                    'strategy' => $profile['strategy'],
                    'salary_per_match' => $profile['salary_per_match'],
                    'started_at' => $now,
                    'updated_at' => $now
                ), $p . '_cpu_shadow_account');
                $count++;
                $sum += $profile['start_capital'];
            }
            $db->commit();
        } catch (Exception $e) {
            $db->rollback();
            throw $e;
        }
        return array('clubs' => $count, 'start_capital_total' => $sum, 'started_at' => $now);
    }

    // ---------------------------------------------------------------- phase 2: live

    public static function hasEvent(WebSoccer $websoccer, DbConnection $db, $event) {
        self::ensureSchema($websoccer, $db);
        $result = $db->executeQuery("SELECT created_at FROM " . self::prefix($websoccer) . "_cpu_economy_log WHERE event = '"
            . $db->connection->real_escape_string($event) . "' ORDER BY id DESC LIMIT 1");
        $row = $result->fetch_array();
        $result->free();
        return $row ? (int) $row['created_at'] : 0;
    }

    private static function logEvent(WebSoccer $websoccer, DbConnection $db, $event, $adminId, $data) {
        self::ensureSchema($websoccer, $db);
        $db->queryInsert(array(
            'event' => $event,
            'created_at' => (int) $websoccer->getNowAsTimestamp(),
            'admin_id' => (int) $adminId,
            'data' => json_encode($data)
        ), self::prefix($websoccer) . '_cpu_economy_log');
    }

    /**
     * 0..1, 1 = top of the table. Current league table (points, goal difference, goals),
     * until there is a finished season to take the previous position from.
     */
    private static function getLeaguePositionScore(WebSoccer $websoccer, DbConnection $db, $team) {
        $p = self::prefix($websoccer);
        $points = (int) $team['sa_punkte'];
        $diff = (int) $team['sa_tore'] - (int) $team['sa_gegentore'];
        $goals = (int) $team['sa_tore'];
        $result = $db->executeQuery("SELECT COUNT(*) AS teams,
                SUM(CASE WHEN sa_punkte > {$points}
                    OR (sa_punkte = {$points} AND (sa_tore - sa_gegentore) > {$diff})
                    OR (sa_punkte = {$points} AND (sa_tore - sa_gegentore) = {$diff} AND sa_tore > {$goals})
                    THEN 1 ELSE 0 END) AS better
            FROM {$p}_verein WHERE liga_id = " . (int) $team['liga_id'] . " AND status = '1'");
        $row = $result->fetch_array();
        $result->free();
        $teams = (int) $row['teams'];
        if ($teams <= 1) {
            return 0.5;
        }
        return 1 - ((int) $row['better']) / ($teams - 1);
    }

    /**
     * TV money for both clubs of a completed league match and the investor payment for superclubs.
     * Only in mode "live". Called from DataUpdateSimulatorObserver after the table update; the
     * completion lock of Task 1205 makes sure this runs once per match.
     * TV money per match = base of the league level x (0.5 + 0.5 x table score + 0.5 x club size/100),
     * i.e. 50 % equal, 25 % table position, 25 % club size on average.
     */
    public static function creditLeagueMatchMediaIncome(WebSoccer $websoccer, DbConnection $db, $match) {
        if (self::getMode($websoccer) != 'live' || $match->type != 'Ligaspiel') {
            return;
        }
        $p = self::prefix($websoccer);
        $investor = self::cfgInt($websoccer, 'superclub_investor_per_matchday', 500000);
        foreach (array($match->homeTeam, $match->guestTeam) as $simTeam) {
            if ($simTeam->isNationalTeam) {
                continue;
            }
            try {
                $result = $db->executeQuery("SELECT T.id, T.liga_id, T.superclub, T.cpu_club_size, T.sa_punkte, T.sa_tore, T.sa_gegentore,
                        COALESCE(L.division, 4) AS division
                    FROM {$p}_verein AS T LEFT JOIN {$p}_liga AS L ON L.id = T.liga_id
                    WHERE T.id = " . (int) $simTeam->id);
                $team = $result->fetch_array();
                $result->free();
                if (!$team) {
                    continue;
                }
                $base = self::getTvMoneyPerMatch($websoccer, $team['division']);
                $score = self::getLeaguePositionScore($websoccer, $db, $team);
                $size = max(0, min(100, (int) $team['cpu_club_size'])) / 100;
                $tv = (int) (round($base * (0.5 + 0.5 * $score + 0.5 * $size) / 1000) * 1000);
                if ($tv > 0) {
                    BankAccountDataService::creditAmount($websoccer, $db, (int) $team['id'], $tv, 'tv_money_subject', 'tv_money_sender');
                }
                if ((int) $team['superclub'] == 1 && $investor > 0) {
                    BankAccountDataService::creditAmount($websoccer, $db, (int) $team['id'], $investor, 'superclub_investor_subject', 'superclub_investor_sender');
                }
            } catch (Exception $e) {
                error_log('[ComputerEconomy] TV/Investor fuer Verein ' . (int) $simTeam->id . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * Preconditions for the one-time season opening booking.
     */
    public static function getLiveChecks(WebSoccer $websoccer, DbConnection $db) {
        return array(
            'mode_live' => (self::getMode($websoccer) == 'live'),
            'transactions_on' => !((bool) $websoccer->getConfig('no_transactions_for_teams_without_user')),
            'columns' => self::hasClubColumns($websoccer, $db),
            'floor' => (int) ComputerBudgetProtectionDataService::getFloor($websoccer),
            'opening_done' => self::hasEvent($websoccer, $db, 'season_opening')
        );
    }

    /**
     * One-time: sets every CPU club to its start capital by booking the difference
     * ("Saisoneroeffnung"), stores size and strategy, logs the event.
     */
    public static function bookSeasonOpening(WebSoccer $websoccer, DbConnection $db, $adminId) {
        $checks = self::getLiveChecks($websoccer, $db);
        if (!$checks['columns']) {
            throw new Exception('Die neuen Felder in cm23_verein fehlen (sql/task1206_1_schema.sql).');
        }
        if (!$checks['mode_live']) {
            throw new Exception('Zuerst in den Einstellungen „CPU-Wirtschaft: Modus“ auf „live“ stellen.');
        }
        if (!$checks['transactions_on']) {
            throw new Exception('Zuerst in den Einstellungen „Vereine ohne Manager sollen weder Einnahmen noch Ausgaben haben“ ausschalten.');
        }
        if ($checks['opening_done']) {
            throw new Exception('Die Saisoneröffnung wurde bereits am ' . date('d.m.Y H:i', $checks['opening_done']) . ' gebucht.');
        }
        $p = self::prefix($websoccer);
        $profiles = self::computeProfiles($websoccer, $db);
        $clubs = 0;
        $credited = 0;
        $debited = 0;
        foreach ($profiles as $id => $profile) {
            $db->queryUpdate(array('cpu_club_size' => $profile['club_size']), $p . '_verein', 'id = %d', $id);
            if (!$profile['is_cpu']) {
                continue;
            }
            $db->queryUpdate(array('cpu_strategy' => $profile['strategy']), $p . '_verein', 'id = %d', $id);
            $diff = (int) $profile['start_capital'] - (int) $profile['budget'];
            if ($diff > 0) {
                BankAccountDataService::creditAmount($websoccer, $db, $id, $diff, 'cpu_season_opening_subject', 'cpu_season_opening_sender');
                $credited += $diff;
            } elseif ($diff < 0) {
                BankAccountDataService::debitAmount($websoccer, $db, $id, 0 - $diff, 'cpu_season_opening_subject', 'cpu_season_opening_sender');
                $debited += 0 - $diff;
            }
            $clubs++;
        }
        $data = array('clubs' => $clubs, 'credited' => $credited, 'debited' => $debited);
        // CM23 Task 1208: Saisonbudgets sofort anlegen, damit die CPU nicht bis zum naechsten Tageslauf wartet
        if (class_exists('ComputerEconomyManagerService')) {
            $data['budgets'] = ComputerEconomyManagerService::ensureSeasonBudgets($websoccer, $db);
        }
        self::logEvent($websoccer, $db, 'season_opening', $adminId, $data);
        return $data;
    }

    // ---------------------------------------------------------------- evaluation

    private static function median(array $values) {
        if (empty($values)) {
            return 0;
        }
        sort($values);
        return $values[(int) floor(count($values) / 2)];
    }

    public static function getEvaluation(WebSoccer $websoccer, DbConnection $db) {
        self::ensureSchema($websoccer, $db);
        $p = self::prefix($websoccer);

        $accounts = array();
        $startedAt = 0;
        $result = $db->executeQuery("SELECT A.*, T.name, T.superclub, T.sponsor_id, T.finanz_budget, T.liga_id, COALESCE(L.division, 4) AS division
            FROM {$p}_cpu_shadow_account AS A
            INNER JOIN {$p}_verein AS T ON T.id = A.verein_id
            LEFT JOIN {$p}_liga AS L ON L.id = T.liga_id");
        while ($row = $result->fetch_array()) {
            $accounts[(int) $row['verein_id']] = $row;
            if ($startedAt == 0 || (int) $row['started_at'] < $startedAt) {
                $startedAt = (int) $row['started_at'];
            }
        }
        $result->free();

        $eval = array(
            'mode' => self::getMode($websoccer),
            'started_at' => $startedAt,
            'clubs' => count($accounts),
            'shadow_subjects' => array(),
            'real_subjects' => array(),
            'divisions' => array(),
            'worst' => array(),
            'totals' => array()
        );
        if (empty($accounts)) {
            return $eval;
        }

        // shadow bookings by subject
        $result = $db->executeQuery("SELECT verwendung, COUNT(*) AS cnt, SUM(betrag) AS amount FROM {$p}_cpu_konto_shadow GROUP BY verwendung ORDER BY SUM(betrag) DESC");
        while ($row = $result->fetch_array()) {
            $eval['shadow_subjects'][] = $row;
        }
        $result->free();

        // real bookings of CPU clubs since the start (academy etc.), without the subsidy
        $realByClub = array();
        $result = $db->executeQuery("SELECT K.verein_id, K.verwendung, COUNT(*) AS cnt, SUM(K.betrag) AS amount
            FROM {$p}_konto AS K
            INNER JOIN {$p}_cpu_shadow_account AS A ON A.verein_id = K.verein_id
            WHERE K.datum >= " . (int) $startedAt . " AND K.verwendung <> 'CPU-Grundfinanzierung'
            GROUP BY K.verein_id, K.verwendung");
        $realSubjects = array();
        while ($row = $result->fetch_array()) {
            $id = (int) $row['verein_id'];
            $realByClub[$id] = (isset($realByClub[$id]) ? $realByClub[$id] : 0) + (int) $row['amount'];
            $s = $row['verwendung'];
            if (!isset($realSubjects[$s])) {
                $realSubjects[$s] = array('verwendung' => $s, 'cnt' => 0, 'amount' => 0);
            }
            $realSubjects[$s]['cnt'] += (int) $row['cnt'];
            $realSubjects[$s]['amount'] += (int) $row['amount'];
        }
        $result->free();
        $eval['real_subjects'] = array_values($realSubjects);

        // league matches since the start (basis for the TV money and investor estimate)
        $matches = array();
        $result = $db->executeQuery("SELECT club, COUNT(*) AS cnt FROM (
                SELECT home_verein AS club FROM {$p}_spiel WHERE berechnet = '1' AND spieltyp = 'Ligaspiel' AND datum >= " . (int) $startedAt . "
                UNION ALL
                SELECT gast_verein AS club FROM {$p}_spiel WHERE berechnet = '1' AND spieltyp = 'Ligaspiel' AND datum >= " . (int) $startedAt . "
            ) AS M GROUP BY club");
        while ($row = $result->fetch_array()) {
            $matches[(int) $row['club']] = (int) $row['cnt'];
        }
        $result->free();

        // clubs with an active sponsor; estimate for the others = league average of b_spiel
        $withSponsor = array();
        $result = $db->executeQuery("SELECT DISTINCT team_id FROM {$p}_sponsor_contract WHERE status = 'active'");
        while ($row = $result->fetch_array()) {
            $withSponsor[(int) $row['team_id']] = TRUE;
        }
        $result->free();
        $sponsorAvg = array();
        $result = $db->executeQuery("SELECT liga_id, AVG(b_spiel) AS avg_match FROM {$p}_sponsor GROUP BY liga_id");
        while ($row = $result->fetch_array()) {
            $sponsorAvg[(int) $row['liga_id']] = (int) $row['avg_match'];
        }
        $result->free();

        $investor = self::cfgInt($websoccer, 'superclub_investor_per_matchday', 500000);
        $reserveMatches = self::cfgInt($websoccer, 'cpu_min_reserve_matches', 8);

        $rows = array();
        $totStart = 0; $totShadow = 0; $totReal = 0; $totEst = 0; $totBudget = 0;
        foreach ($accounts as $id => $a) {
            $m = isset($matches[$id]) ? $matches[$id] : 0;
            $tv = $m * self::getTvMoneyPerMatch($websoccer, $a['division']);
            $inv = ((int) $a['superclub'] == 1) ? $m * $investor : 0;
            $hasSponsor = isset($withSponsor[$id]) || (int) $a['sponsor_id'] > 0;
            $spEst = $hasSponsor ? 0 : $m * (isset($sponsorAvg[(int) $a['liga_id']]) ? $sponsorAvg[(int) $a['liga_id']] : 0);
            $real = isset($realByClub[$id]) ? $realByClub[$id] : 0;
            $balance = (int) $a['balance'] + $real;
            $estimated = $balance + $tv + $inv + $spEst;
            $reserve = $reserveMatches * (int) $a['salary_per_match'];
            $row = array(
                'team_id' => $id, 'name' => $a['name'], 'division' => (int) $a['division'],
                'club_size' => (int) $a['club_size'], 'strategy' => $a['strategy'],
                'start' => (int) $a['start_balance'], 'shadow' => (int) $a['balance'] - (int) $a['start_balance'],
                'real' => $real, 'balance' => $balance, 'tv' => $tv, 'investor' => $inv, 'sponsor_est' => $spEst,
                'estimated' => $estimated, 'reserve' => $reserve, 'matches' => $m,
                'budget' => (int) $a['finanz_budget']
            );
            $rows[] = $row;
            $d = min(4, max(1, (int) $a['division']));
            if (!isset($eval['divisions'][$d])) {
                $eval['divisions'][$d] = array('clubs' => 0, 'balance' => array(), 'estimated' => array(), 'start' => array(), 'below_zero' => 0, 'below_reserve' => 0, 'below_zero_est' => 0, 'below_reserve_est' => 0);
            }
            $div =& $eval['divisions'][$d];
            $div['clubs']++;
            $div['balance'][] = $balance;
            $div['estimated'][] = $estimated;
            $div['start'][] = (int) $a['start_balance'];
            if ($balance < 0) $div['below_zero']++;
            if ($balance < $reserve) $div['below_reserve']++;
            if ($estimated < 0) $div['below_zero_est']++;
            if ($estimated < $reserve) $div['below_reserve_est']++;
            unset($div);
            $totStart += (int) $a['start_balance'];
            $totShadow += (int) $a['balance'] - (int) $a['start_balance'];
            $totReal += $real;
            $totEst += $estimated;
            $totBudget += (int) $a['finanz_budget'];
        }
        foreach ($eval['divisions'] as $d => $div) {
            $eval['divisions'][$d]['median_start'] = self::median($div['start']);
            $eval['divisions'][$d]['median_balance'] = self::median($div['balance']);
            $eval['divisions'][$d]['median_estimated'] = self::median($div['estimated']);
            unset($eval['divisions'][$d]['balance'], $eval['divisions'][$d]['estimated'], $eval['divisions'][$d]['start']);
        }
        ksort($eval['divisions']);

        usort($rows, function ($x, $y) {
            return ($x['estimated'] - $x['reserve']) <=> ($y['estimated'] - $y['reserve']);
        });
        $eval['worst'] = array_slice($rows, 0, 25);
        $eval['all'] = $rows;

        // human clubs for comparison
        $human = array();
        $result = $db->executeQuery("SELECT finanz_budget FROM {$p}_verein WHERE user_id > 0 AND nationalteam = '0' AND status = '1'");
        while ($row = $result->fetch_array()) {
            $human[] = (int) $row['finanz_budget'];
        }
        $result->free();

        $eval['totals'] = array(
            'start' => $totStart, 'shadow' => $totShadow, 'real' => $totReal, 'estimated' => $totEst,
            'current_budget' => $totBudget, 'human_median_budget' => self::median($human), 'human_clubs' => count($human)
        );
        return $eval;
    }
}
?>

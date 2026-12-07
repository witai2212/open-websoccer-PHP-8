<?php
/******************************************************

  CM23 Task 1208 | CPU-Wirtschaft Phase 3a: Entscheidungen der CPU-Vereine

  Alles hier wirkt nur im Modus cpu_economy_mode = live.
  - Saisonbudget mit Toepfen (cm23_cpu_budget), Strategie inkl. Ab-/Aufstieg
  - Ticketpreise, Sponsor, Stadion-Namensrechte
  - Stadion-Reparaturen
  - Pruefung von Transfergeboten (Topf, Gehaltsgrenze, Reserve), Hoechstpreis nach Dringlichkeit
  - Verkaeufe (Notverkauf, Gehaltsgrenze, Ausbildungsverein)
  - Vertragsverlaengerung gegen die Gehaltsgrenze
  - Merchandising-Pauschale je Heimspiel

******************************************************/

class ComputerEconomyManagerService {

    // pot shares by strategy: salary, transfer, infra, youth, reserve (sum 100)
    private static $_potShares = array(
        'ausbildung' => array(50, 10, 10, 20, 10),
        'etabliert'  => array(55, 20, 10, 7, 8),
        'angriff'    => array(55, 30, 8, 5, 2),
        'sparkurs'   => array(60, 5, 5, 5, 25)
    );
    private static $_spendQuota = array('ausbildung' => 0.95, 'etabliert' => 1.0, 'angriff' => 1.05, 'sparkurs' => 0.9);
    private static $_budgetCache = array();
    private static $_incomeCache = array();

    private static function prefix(WebSoccer $websoccer) {
        return $websoccer->getConfig('db_prefix');
    }

    public static function isLive(WebSoccer $websoccer) {
        return class_exists('ComputerEconomyDataService') && ComputerEconomyDataService::getMode($websoccer) == 'live';
    }

    private static function cfg(WebSoccer $websoccer, $name, $default) {
        return ComputerEconomyDataService::cfgInt($websoccer, $name, $default);
    }

    private static function fetchOne(DbConnection $db, $sql) {
        $result = $db->executeQuery($sql);
        $row = $result->fetch_array();
        $result->free();
        return $row ? $row : NULL;
    }

    private static function isComputerClub(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $row = self::fetchOne($db, "SELECT user_id, nationalteam FROM " . self::prefix($websoccer) . "_verein WHERE id = " . (int) $teamId);
        return $row && (int) $row['user_id'] <= 0 && $row['nationalteam'] == '0';
    }

    private static function forget($teamId) {
        unset(self::$_budgetCache[(int) $teamId], self::$_incomeCache[(int) $teamId]);
    }

    // ================================================================ daily run

    /**
     * Once a day from reload_content.php. Returns counters for the log.
     */
    public static function runDaily(WebSoccer $websoccer, DbConnection $db) {
        $stats = array('budgets' => 0, 'sponsors' => 0, 'naming' => 0, 'tickets' => 0, 'repairs' => 0, 'repair_amount' => 0, 'staff' => 0, 'scouting' => 0);
        if (!self::isLive($websoccer)) {
            return $stats;
        }
        ComputerEconomyDataService::ensureSchema($websoccer, $db);
        $stats['budgets'] = self::ensureSeasonBudgets($websoccer, $db);

        $p = self::prefix($websoccer);
        $teams = array();
        $result = $db->executeQuery("SELECT id FROM {$p}_verein WHERE (user_id IS NULL OR user_id <= 0) AND nationalteam = '0' AND status = '1'");
        while ($row = $result->fetch_array()) {
            $teams[] = (int) $row['id'];
        }
        $result->free();

        foreach ($teams as $teamId) {
            try {
                if (self::ensureSponsor($websoccer, $db, $teamId)) {
                    $stats['sponsors']++;
                }
                if (self::ensureNamingRights($websoccer, $db, $teamId)) {
                    $stats['naming']++;
                }
                if (self::adjustTicketPrices($websoccer, $db, $teamId)) {
                    $stats['tickets']++;
                }
                $repair = self::repairStadium($websoccer, $db, $teamId);
                $stats['repairs'] += $repair['count'];
                $stats['repair_amount'] += $repair['amount'];
                $stats['staff'] += self::manageStaff($websoccer, $db, $teamId);
                if (self::manageScoutingDepartment($websoccer, $db, $teamId)) {
                    $stats['scouting']++;
                }
            } catch (Exception $e) {
                error_log('[ComputerEconomyManager] Verein ' . $teamId . ': ' . $e->getMessage());
            }
            self::forget($teamId);
        }
        self::updateSpentValues($websoccer, $db);
        return $stats;
    }

    // ================================================================ season budget

    private static function getCurrentSeasons(WebSoccer $websoccer, DbConnection $db) {
        $seasons = array();
        $result = $db->executeQuery("SELECT liga_id, MAX(id) AS season_id FROM " . self::prefix($websoccer) . "_saison WHERE beendet = '0' GROUP BY liga_id");
        while ($row = $result->fetch_array()) {
            $seasons[(int) $row['liga_id']] = (int) $row['season_id'];
        }
        $result->free();
        return $seasons;
    }

    /**
     * Creates the budget row for every CPU club whose league is in a season the club has no budget for yet.
     * This covers the live start (mid-season) and every new season after the rollover.
     */
    public static function ensureSeasonBudgets(WebSoccer $websoccer, DbConnection $db) {
        $p = self::prefix($websoccer);
        $seasons = self::getCurrentSeasons($websoccer, $db);
        $pending = array();
        $result = $db->executeQuery("SELECT T.id, T.liga_id, T.cpu_budget_season_id FROM {$p}_verein AS T
            WHERE (T.user_id IS NULL OR T.user_id <= 0) AND T.nationalteam = '0' AND T.status = '1'");
        while ($row = $result->fetch_array()) {
            $season = isset($seasons[(int) $row['liga_id']]) ? $seasons[(int) $row['liga_id']] : 0;
            if ($season > 0 && (int) $row['cpu_budget_season_id'] != $season) {
                $pending[(int) $row['id']] = $season;
            }
        }
        $result->free();
        if (empty($pending)) {
            return 0;
        }
        $profiles = ComputerEconomyDataService::computeProfiles($websoccer, $db);
        $count = 0;
        foreach ($pending as $teamId => $seasonId) {
            if (!isset($profiles[$teamId])) {
                continue;
            }
            try {
                self::createSeasonBudget($websoccer, $db, $teamId, $seasonId, $profiles[$teamId]);
                $count++;
            } catch (Exception $e) {
                error_log('[ComputerEconomyManager] Budget Verein ' . $teamId . ': ' . $e->getMessage());
            }
        }
        return $count;
    }

    private static function getLeagueMatchCounts(WebSoccer $websoccer, DbConnection $db, $teamId, $seasonId) {
        $row = self::fetchOne($db, "SELECT COUNT(*) AS total, SUM(CASE WHEN berechnet = '1' THEN 1 ELSE 0 END) AS played
            FROM " . self::prefix($websoccer) . "_spiel WHERE saison_id = " . (int) $seasonId . " AND spieltyp = 'Ligaspiel'
            AND (home_verein = " . (int) $teamId . " OR gast_verein = " . (int) $teamId . ")");
        return array('total' => (int) $row['total'], 'played' => (int) $row['played']);
    }

    /**
     * Expected income per league match: TV + sponsor + half of (home ticket revenue + merchandising) + investor.
     */
    public static function estimateIncomePerMatch(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $teamId = (int) $teamId;
        if (isset(self::$_incomeCache[$teamId])) {
            return self::$_incomeCache[$teamId];
        }
        $p = self::prefix($websoccer);
        $team = self::fetchOne($db, "SELECT T.liga_id, T.superclub, T.fan_mood, COALESCE(L.division, 4) AS division,
                COALESCE(L.preis_steh, 0) AS price_stand, COALESCE(L.preis_sitz, 0) AS price_seat,
                (COALESCE(S.p_steh,0) + COALESCE(S.p_sitz,0) + COALESCE(S.p_haupt_steh,0) + COALESCE(S.p_haupt_sitz,0) + COALESCE(S.p_vip,0)) AS capacity
            FROM {$p}_verein AS T LEFT JOIN {$p}_liga AS L ON L.id = T.liga_id LEFT JOIN {$p}_stadion AS S ON S.id = T.stadion_id
            WHERE T.id = " . $teamId);
        if (!$team) {
            return 0;
        }
        $tv = ComputerEconomyDataService::getTvMoneyPerMatch($websoccer, $team['division']);
        $sponsor = self::fetchOne($db, "SELECT b_spiel FROM {$p}_sponsor_contract WHERE team_id = " . $teamId . " AND status = 'active' ORDER BY id DESC LIMIT 1");
        if ($sponsor) {
            $sponsorPerMatch = (int) $sponsor['b_spiel'];
        } else {
            $avg = self::fetchOne($db, "SELECT AVG(b_spiel) AS avg_match FROM {$p}_sponsor WHERE liga_id = " . (int) $team['liga_id']);
            $sponsorPerMatch = $avg ? (int) $avg['avg_match'] : 0;
        }
        $att = self::fetchOne($db, "SELECT AVG(total_revenue) AS revenue, AVG(total_visitors) AS visitors FROM (
                SELECT total_revenue, total_visitors FROM {$p}_stadium_attendance_log WHERE team_id = " . $teamId . " ORDER BY id DESC LIMIT 10) AS A");
        if ($att && (int) $att['visitors'] > 0) {
            $ticket = (int) $att['revenue'];
            $visitors = (int) $att['visitors'];
        } else {
            $visitors = (int) round((int) $team['capacity'] * 0.6);
            $ticket = (int) round($visitors * max(1, ((int) $team['price_stand'] + (int) $team['price_seat']) / 2));
        }
        $merch = (int) round($visitors * self::getMerchPerSpectator($websoccer) * (0.5 + (int) $team['fan_mood'] / 200));
        $investor = ((int) $team['superclub'] == 1) ? self::cfg($websoccer, 'superclub_investor_per_matchday', 500000) : 0;
        self::$_incomeCache[$teamId] = (int) ($tv + $sponsorPerMatch + ($ticket + $merch) / 2 + $investor);
        return self::$_incomeCache[$teamId];
    }

    private static function getMerchPerSpectator(WebSoccer $websoccer) {
        return max(0, self::cfg($websoccer, 'cpu_merch_per_spectator', 3));
    }

    private static function getSalarySum(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $row = self::fetchOne($db, "SELECT COALESCE(SUM(vertrag_gehalt), 0) AS salary FROM " . self::prefix($websoccer) . "_spieler WHERE verein_id = " . (int) $teamId . " AND status = '1'");
        return (int) $row['salary'];
    }

    private static function getReserve(WebSoccer $websoccer, $salarySum) {
        return max(1, self::cfg($websoccer, 'cpu_min_reserve_matches', 8)) * (int) $salarySum;
    }

    private static function determineStrategy(WebSoccer $websoccer, DbConnection $db, $teamId, $profile, $budget, $reserve) {
        $p = self::prefix($websoccer);
        $size = (int) $profile['club_size'];
        $strategy = ($size >= 70) ? 'angriff' : (($size >= 35) ? 'etabliert' : 'ausbildung');

        // previous season: profit/loss and league level (promotion / relegation)
        $last = self::fetchOne($db, "SELECT H.profit_loss, COALESCE(L.division, 0) AS division FROM {$p}_finance_season_history AS H
            LEFT JOIN {$p}_liga AS L ON L.id = H.league_id WHERE H.verein_id = " . (int) $teamId . " ORDER BY H.season_id DESC LIMIT 1");
        $relegated = $last && (int) $last['division'] > 0 && (int) $profile['division'] > (int) $last['division'];
        $promoted = $last && (int) $last['division'] > 0 && (int) $profile['division'] < (int) $last['division'];

        if ($budget < $reserve) {
            return 'sparkurs';
        }
        if ($last && (int) $last['profit_loss'] < 0 && $budget < 2 * $reserve) {
            return 'sparkurs';
        }
        if ($relegated && $budget <= 2 * $reserve) {
            return 'sparkurs';
        }
        if ($promoted && $budget >= 2 * $reserve) {
            return 'angriff';
        }
        return $strategy;
    }

    public static function createSeasonBudget(WebSoccer $websoccer, DbConnection $db, $teamId, $seasonId, $profile) {
        $p = self::prefix($websoccer);
        self::forget($teamId);
        $team = self::fetchOne($db, "SELECT finanz_budget FROM {$p}_verein WHERE id = " . (int) $teamId);
        $budget = (int) $team['finanz_budget'];
        $salarySum = self::getSalarySum($websoccer, $db, $teamId);
        $reserve = self::getReserve($websoccer, $salarySum);
        $strategy = self::determineStrategy($websoccer, $db, $teamId, $profile, $budget, $reserve);

        // expected income for the rest of the season (live start mid-season) or the whole season
        $counts = self::getLeagueMatchCounts($websoccer, $db, $teamId, $seasonId);
        $remaining = max(1, $counts['total'] - $counts['played']);
        $expected = self::estimateIncomePerMatch($websoccer, $db, $teamId) * $remaining;

        $quota = self::$_spendQuota[$strategy];
        $release = ($strategy == 'sparkurs') ? 0 : 0.3;
        $total = (int) round($quota * $expected + $release * max(0, $budget - $reserve));
        $shares = self::$_potShares[$strategy];
        $pots = array();
        foreach (array('pot_salary', 'pot_transfer', 'pot_infra', 'pot_youth', 'pot_reserve') as $i => $key) {
            $pots[$key] = (int) round($total * $shares[$i] / 100);
        }
        $now = (int) $websoccer->getNowAsTimestamp();
        $db->executeQuery("DELETE FROM {$p}_cpu_budget WHERE verein_id = " . (int) $teamId . " AND season_id = " . (int) $seasonId);
        $db->queryInsert(array_merge(array(
            'verein_id' => (int) $teamId,
            'season_id' => (int) $seasonId,
            'expected_income' => $expected,
            'budget_total' => $total,
            'spent_salary' => 0, 'spent_transfer' => 0, 'spent_infra' => 0, 'spent_youth' => 0,
            'strategy' => $strategy,
            'club_size' => (int) $profile['club_size'],
            'created_at' => $now,
            'updated_at' => $now
        ), $pots), $p . '_cpu_budget');
        $db->queryUpdate(array(
            'cpu_strategy' => $strategy,
            'cpu_club_size' => (int) $profile['club_size'],
            'cpu_budget_season_id' => (int) $seasonId
        ), $p . '_verein', 'id = %d', (int) $teamId);

        self::setInitialTicketPrices($websoccer, $db, $teamId, (int) $profile['club_size']);
        self::forget($teamId);
    }

    /**
     * Current budget row incl. what has been used of each pot (from the bookings since the budget was created).
     */
    public static function getBudgetStatus(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $teamId = (int) $teamId;
        if (isset(self::$_budgetCache[$teamId])) {
            return self::$_budgetCache[$teamId];
        }
        $p = self::prefix($websoccer);
        $row = self::fetchOne($db, "SELECT B.* FROM {$p}_cpu_budget AS B INNER JOIN {$p}_verein AS T ON T.id = B.verein_id AND T.cpu_budget_season_id = B.season_id
            WHERE B.verein_id = " . $teamId);
        if (!$row) {
            return NULL;
        }
        $used = array('transfer_buy' => 0, 'transfer_sell' => 0, 'salary' => 0, 'infra' => 0, 'youth' => 0, 'youth_sell' => 0);
        $result = $db->executeQuery("SELECT verwendung, SUM(CASE WHEN betrag < 0 THEN -betrag ELSE 0 END) AS spent,
                SUM(CASE WHEN betrag > 0 THEN betrag ELSE 0 END) AS earned
            FROM {$p}_konto WHERE verein_id = " . $teamId . " AND datum >= " . (int) $row['created_at'] . " GROUP BY verwendung");
        while ($k = $result->fetch_array()) {
            $group = BankAccountDataService::getFinanceGroupOfSubject($k['verwendung']);
            if ($k['verwendung'] == 'youthteam_transferfee_subject') {
                // CM23 Task 1211: Ablösen der Jugend laufen über den Jugend-Topf
                $used['youth'] += (int) $k['spent'];
                $used['youth_sell'] += (int) $k['earned'];
            } elseif ($group == 'transfers') {
                $used['transfer_buy'] += (int) $k['spent'];
                $used['transfer_sell'] += (int) $k['earned'];
            } elseif ($group == 'match_operations') {
                $used['salary'] += (int) $k['spent'];
            } elseif ($group == 'stadium') {
                $used['infra'] += (int) $k['spent'];
            } elseif ($group == 'youth' || $group == 'scouting') {
                $used['youth'] += (int) $k['spent'];
            }
        }
        $result->free();
        $saleShare = max(0, min(100, self::cfg($websoccer, 'cpu_transfer_sale_to_pot_percent', 70))) / 100;
        $row['used'] = $used;
        $row['transfer_available'] = (int) $row['pot_transfer'] + (int) round($saleShare * $used['transfer_sell']) - $used['transfer_buy'];
        $row['infra_available'] = (int) $row['pot_infra'] - $used['infra'];
        $row['youth_available'] = (int) $row['pot_youth'] + (int) round($saleShare * $used['youth_sell']) - $used['youth'];
        self::$_budgetCache[$teamId] = $row;
        return $row;
    }

    private static function updateSpentValues(WebSoccer $websoccer, DbConnection $db) {
        $p = self::prefix($websoccer);
        $ids = array();
        $result = $db->executeQuery("SELECT B.verein_id FROM {$p}_cpu_budget AS B INNER JOIN {$p}_verein AS T ON T.id = B.verein_id AND T.cpu_budget_season_id = B.season_id");
        while ($row = $result->fetch_array()) {
            $ids[] = (int) $row['verein_id'];
        }
        $result->free();
        foreach ($ids as $teamId) {
            self::forget($teamId);
            $status = self::getBudgetStatus($websoccer, $db, $teamId);
            if (!$status) {
                continue;
            }
            $db->queryUpdate(array(
                'spent_salary' => $status['used']['salary'],
                'spent_transfer' => $status['used']['transfer_buy'] - $status['used']['transfer_sell'],
                'spent_infra' => $status['used']['infra'],
                'spent_youth' => $status['used']['youth'],
                'updated_at' => (int) $websoccer->getNowAsTimestamp()
            ), $p . '_cpu_budget', 'verein_id = %d AND season_id = %d', array($teamId, (int) $status['season_id']));
            self::forget($teamId);
        }
    }

    // ================================================================ income: tickets, sponsor, naming

    private static function setInitialTicketPrices(WebSoccer $websoccer, DbConnection $db, $teamId, $size) {
        $p = self::prefix($websoccer);
        $league = self::fetchOne($db, "SELECT L.preis_steh, L.preis_sitz, L.preis_vip FROM {$p}_verein AS T INNER JOIN {$p}_liga AS L ON L.id = T.liga_id WHERE T.id = " . (int) $teamId);
        if (!$league) {
            return;
        }
        $f = 0.8 + 0.4 * max(0, min(100, (int) $size)) / 100;
        $stand = max(1, (int) round((int) $league['preis_steh'] * $f));
        $seat = max(1, (int) round((int) $league['preis_sitz'] * $f));
        $vip = max(1, (int) round((int) $league['preis_vip'] * $f));
        $db->queryUpdate(array(
            'preis_stehen' => min(32000, $stand),
            'preis_sitz' => min(32000, $seat),
            'preis_haupt_stehen' => min(32000, (int) round($stand * 1.2)),
            'preis_haupt_sitze' => min(32000, (int) round($seat * 1.2)),
            'preis_vip' => min(32000, $vip)
        ), $p . '_verein', 'id = %d', (int) $teamId);
    }

    /**
     * After a new home match: utilisation below 60 % -> prices -5 %, above 95 % -> +5 %,
     * always within 50 % to 150 % of the league average.
     */
    private static function adjustTicketPrices(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $p = self::prefix($websoccer);
        $budget = self::getBudgetStatus($websoccer, $db, $teamId);
        if (!$budget) {
            return FALSE;
        }
        // only home matches since the last daily run (updated_at is set by every daily run)
        $log = self::fetchOne($db, "SELECT total_visitors, total_capacity FROM {$p}_stadium_attendance_log
            WHERE team_id = " . (int) $teamId . " AND created_date > " . (int) $budget['updated_at'] . " ORDER BY id DESC LIMIT 1");
        if (!$log || (int) $log['total_capacity'] <= 0) {
            return FALSE;
        }
        $rate = (int) $log['total_visitors'] / (int) $log['total_capacity'];
        if ($rate >= 0.6 && $rate <= 0.95) {
            return FALSE;
        }
        $factor = ($rate < 0.6) ? 0.95 : 1.05;
        $row = self::fetchOne($db, "SELECT T.preis_stehen, T.preis_sitz, T.preis_haupt_stehen, T.preis_haupt_sitze, T.preis_vip,
                L.preis_steh AS l_steh, L.preis_sitz AS l_sitz, L.preis_vip AS l_vip
            FROM {$p}_verein AS T INNER JOIN {$p}_liga AS L ON L.id = T.liga_id WHERE T.id = " . (int) $teamId);
        if (!$row) {
            return FALSE;
        }
        $clamp = function ($value, $avg) {
            $avg = max(1, (float) $avg);
            return (int) max(max(1, round($avg * 0.5)), min(round($avg * 1.5), min(32000, $value)));
        };
        $db->queryUpdate(array(
            'preis_stehen' => $clamp(round($row['preis_stehen'] * $factor), $row['l_steh']),
            'preis_sitz' => $clamp(round($row['preis_sitz'] * $factor), $row['l_sitz']),
            'preis_haupt_stehen' => $clamp(round($row['preis_haupt_stehen'] * $factor), $row['l_steh'] * 1.2),
            'preis_haupt_sitze' => $clamp(round($row['preis_haupt_sitze'] * $factor), $row['l_sitz'] * 1.2),
            'preis_vip' => $clamp(round($row['preis_vip'] * $factor), $row['l_vip'])
        ), $p . '_verein', 'id = %d', (int) $teamId);
        return TRUE;
    }

    /**
     * Signs a sponsor for the current season if the club has none. Offer type by strategy.
     * Leaves at least one slot of every sponsor free for human managers.
     */
    private static function ensureSponsor(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $p = self::prefix($websoccer);
        $budget = self::getBudgetStatus($websoccer, $db, $teamId);
        if (!$budget) {
            return FALSE;
        }
        $active = self::fetchOne($db, "SELECT id FROM {$p}_sponsor_contract WHERE team_id = " . (int) $teamId
            . " AND season_id = " . (int) $budget['season_id'] . " AND status = 'active' LIMIT 1");
        if ($active) {
            return FALSE;
        }
        $offers = SponsorsDataService::getSponsorOffers($websoccer, $db, $teamId);
        if (empty($offers)) {
            return FALSE;
        }
        $type = ($budget['strategy'] == 'angriff') ? 'risky' : 'safe';
        $best = NULL;
        foreach ($offers as $offer) {
            if ($offer['offer_type'] != $type) {
                continue;
            }
            $slot = self::fetchOne($db, "SELECT S.max_teams, (SELECT COUNT(*) FROM {$p}_sponsor_contract AS C WHERE C.sponsor_id = S.id
                    AND C.season_id = " . (int) $budget['season_id'] . " AND C.status = 'active') AS used
                FROM {$p}_sponsor AS S WHERE S.id = " . (int) $offer['sponsor_id']);
            if ($slot && (int) $slot['max_teams'] > 0 && (int) $slot['used'] + 1 >= (int) $slot['max_teams']) {
                continue;
            }
            if ($best === NULL || (int) $offer['amount_match'] > (int) $best['amount_match']) {
                $best = $offer;
            }
        }
        if ($best === NULL) {
            return FALSE;
        }
        $signed = (bool) SponsorsDataService::signSponsorOffer($websoccer, $db, $teamId, $best['sponsor_id'], $best['offer_type']);
        self::forget($teamId);
        return $signed;
    }

    private static function ensureNamingRights(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $budget = self::getBudgetStatus($websoccer, $db, $teamId);
        if (!$budget || (int) $budget['club_size'] < 50) {
            return FALSE;
        }
        if (StadiumsDataService::getActiveNamingContractByTeamId($websoccer, $db, $teamId)) {
            return FALSE;
        }
        $offers = StadiumsDataService::getStadiumNamingOffers($websoccer, $db, $teamId);
        $best = NULL;
        foreach ($offers as $offer) {
            if ($best === NULL || (int) $offer['base_payout_per_match'] > (int) $best['base_payout_per_match']) {
                $best = $offer;
            }
        }
        if ($best === NULL) {
            return FALSE;
        }
        return (bool) StadiumsDataService::signStadiumNamingOffer($websoccer, $db, $teamId, (int) $best['sponsor_id']);
    }

    // ================================================================ stadium

    /**
     * Repairs one level per type and day up to the target level of the club size.
     * Pitch has priority and is paid as long as the account stays above the reserve,
     * the other types only from the infrastructure pot.
     */
    private static function repairStadium(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $out = array('count' => 0, 'amount' => 0);
        $budget = self::getBudgetStatus($websoccer, $db, $teamId);
        if (!$budget) {
            return $out;
        }
        $stadium = StadiumsDataService::getStadiumByTeamId($websoccer, $db, $teamId);
        if (!$stadium) {
            return $out;
        }
        $targets = self::getStadiumTargets((int) $budget['club_size'], $budget['strategy']);
        $p = self::prefix($websoccer);
        $team = self::fetchOne($db, "SELECT finanz_budget FROM {$p}_verein WHERE id = " . (int) $teamId);
        $reserve = self::getReserve($websoccer, self::getSalarySum($websoccer, $db, $teamId));
        $cash = (int) $team['finanz_budget'];
        $infra = (int) $budget['infra_available'];
        foreach ($targets as $type => $target) {
            $level = (int) $stadium['level_' . $type];
            if ($level >= $target || $level >= 5) {
                continue;
            }
            $cost = (int) StadiumsDataService::computeUpgradeCosts($websoccer, $type, $stadium);
            if ($cost <= 0) {
                continue;
            }
            // Rasen bis Stufe 3 hat Vorrang (Konto ueber Reserve), alles darueber und alle anderen Arten nur aus dem Infrastruktur-Topf
            $affordable = ($type == 'pitch' && $level < 3) ? ($cash - $cost >= $reserve) : ($cost <= $infra && $cash - $cost >= $reserve);
            if (!$affordable) {
                continue;
            }
            BankAccountDataService::debitAmount($websoccer, $db, $teamId, $cost, 'stadium_upgrade_transaction_subject', $stadium['name']);
            $db->queryUpdate(array(
                'level_' . $type => $level + 1,
                'maintenance_' . $type => (int) $websoccer->getConfig('stadium_maintenanceinterval_' . $type)
            ), $p . '_stadion', 'id = %d', (int) $stadium['stadium_id']);
            $cash -= $cost;
            $infra -= $cost;
            $out['count']++;
            $out['amount'] += $cost;
        }
        self::forget($teamId);
        return $out;
    }

    // ================================================================ transfers

    /**
     * Highest price (factor x market value) a CPU club pays, by urgency 0..3 and strategy.
     */
    public static function getMaxPriceFactor(WebSoccer $websoccer, DbConnection $db, $teamId, $urgency) {
        $factors = array(0 => 0.7, 1 => 0.9, 2 => 1.05, 3 => 1.2);
        $factor = $factors[max(0, min(3, (int) $urgency))];
        $budget = self::getBudgetStatus($websoccer, $db, $teamId);
        if ($budget) {
            if ($budget['strategy'] == 'angriff') {
                $factor *= 1.05;
            } elseif ($budget['strategy'] == 'sparkurs') {
                $factor *= 0.9;
            }
        }
        return $factor;
    }

    /**
     * Budget rules for a CPU bid in mode live. Returns '' (ok) or the reject reason.
     * $cost = transfer fee + hand money, $committed = own other leading bids.
     */
    public static function checkComputerBid(WebSoccer $websoccer, DbConnection $db, $teamId, $cost, $salary, $committed) {
        $budget = self::getBudgetStatus($websoccer, $db, $teamId);
        if (!$budget) {
            return 'no_cpu_budget';
        }
        if ((int) $cost + (int) $committed > (int) $budget['transfer_available']) {
            return 'pot_transfer';
        }
        $salarySum = self::getSalarySum($websoccer, $db, $teamId);
        if (!self::fitsSalaryCap($websoccer, $db, $teamId, $salarySum + (int) $salary)) {
            return 'salary_cap';
        }
        $team = self::fetchOne($db, "SELECT finanz_budget FROM " . self::prefix($websoccer) . "_verein WHERE id = " . (int) $teamId);
        if ((int) $team['finanz_budget'] - (int) $cost - (int) $committed < self::getReserve($websoccer, $salarySum + (int) $salary)) {
            return 'reserve';
        }
        return '';
    }

    private static function getSalaryCapPerMatch(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $budget = self::getBudgetStatus($websoccer, $db, $teamId);
        $cap = max(10, min(100, self::cfg($websoccer, 'cpu_salary_cap_percent', 55)));
        if ($budget && $budget['strategy'] == 'ausbildung') {
            $cap = min($cap, 50);
        }
        return (int) round(self::estimateIncomePerMatch($websoccer, $db, $teamId) * $cap / 100);
    }

    public static function fitsSalaryCap(WebSoccer $websoccer, DbConnection $db, $teamId, $salarySum) {
        return (int) $salarySum <= self::getSalaryCapPerMatch($websoccer, $db, $teamId);
    }

    /**
     * Contract renewal of a CPU player (the salary stays the same). Refused only if the club is above its
     * salary cap, the player is not among the 16 strongest and the squad keeps more than 20 players.
     */
    public static function allowContractRenewal(WebSoccer $websoccer, DbConnection $db, $teamId, $playerId) {
        if (!self::isLive($websoccer)) {
            return TRUE;
        }
        try {
            $salarySum = self::getSalarySum($websoccer, $db, $teamId);
            if (self::fitsSalaryCap($websoccer, $db, $teamId, $salarySum)) {
                return TRUE;
            }
            $p = self::prefix($websoccer);
            $squad = self::fetchOne($db, "SELECT COUNT(*) AS cnt FROM {$p}_spieler WHERE verein_id = " . (int) $teamId . " AND status = '1'");
            if ((int) $squad['cnt'] <= 20) {
                return TRUE;
            }
            $rank = self::fetchOne($db, "SELECT COUNT(*) AS better FROM {$p}_spieler AS O, {$p}_spieler AS P
                WHERE P.id = " . (int) $playerId . " AND O.verein_id = " . (int) $teamId . " AND O.status = '1'
                AND (O.w_technik + O.w_staerke + O.w_kondition) > (P.w_technik + P.w_staerke + P.w_kondition)");
            return ((int) $rank['better'] < 16);
        } catch (Exception $e) {
            return TRUE;
        }
    }

    /**
     * Sales of a CPU club in mode live (called from the computer transfer run). Lists at most one player per run.
     * 1. emergency: account below reserve -> most valuable player outside the best 11, minimum bid 75 % MV
     * 2. salary cap exceeded -> highest salary per strength outside the best 11, minimum bid 90 % MV
     * 3. training club after half of the season -> most valuable player up to 23 years, minimum bid 100 % MV
     */
    public static function manageSales(WebSoccer $websoccer, DbConnection $db, $teamId) {
        if (!self::isLive($websoccer)) {
            return '';
        }
        $budget = self::getBudgetStatus($websoccer, $db, $teamId);
        if (!$budget) {
            return '';
        }
        $p = self::prefix($websoccer);
        $listed = self::fetchOne($db, "SELECT COUNT(*) AS cnt FROM {$p}_spieler WHERE verein_id = " . (int) $teamId . " AND transfermarkt = '1'");
        if ((int) $listed['cnt'] >= 3) {
            return '';
        }
        $players = array();
        $result = $db->executeQuery("SELECT id, marktwert, vertrag_gehalt, lending_owner_id, transfer_blocked_until,
                (w_technik + w_staerke + w_kondition) / 3 AS strength, TIMESTAMPDIFF(YEAR, geburtstag, CURDATE()) AS age
            FROM {$p}_spieler WHERE verein_id = " . (int) $teamId . " AND status = '1' AND transfermarkt != '1'
            ORDER BY (w_technik + w_staerke + w_kondition) DESC");
        while ($row = $result->fetch_array()) {
            $players[] = $row;
        }
        $result->free();
        if (count($players) <= 18) {
            return '';
        }
        $now = (int) $websoccer->getNowAsTimestamp();
        $candidates = array();
        foreach (array_slice($players, 11) as $player) {
            if ((int) $player['lending_owner_id'] > 0 || (int) $player['transfer_blocked_until'] > $now) {
                continue;
            }
            $candidates[] = $player;
        }
        $team = self::fetchOne($db, "SELECT finanz_budget FROM {$p}_verein WHERE id = " . (int) $teamId);
        $salarySum = self::getSalarySum($websoccer, $db, $teamId);

        $pick = NULL;
        $factor = 1.0;
        $reason = '';
        if ((int) $team['finanz_budget'] < self::getReserve($websoccer, $salarySum) && count($candidates)) {
            usort($candidates, function ($a, $b) { return (int) $b['marktwert'] <=> (int) $a['marktwert']; });
            $pick = $candidates[0];
            $factor = 0.75;
            $reason = 'emergency';
        } elseif (!self::fitsSalaryCap($websoccer, $db, $teamId, $salarySum) && count($candidates)) {
            usort($candidates, function ($a, $b) {
                return ((int) $b['vertrag_gehalt'] / max(1, (float) $b['strength'])) <=> ((int) $a['vertrag_gehalt'] / max(1, (float) $a['strength']));
            });
            $pick = $candidates[0];
            $factor = 0.9;
            $reason = 'salary_cap';
        } elseif ($budget['strategy'] == 'ausbildung') {
            $counts = self::getLeagueMatchCounts($websoccer, $db, $teamId, (int) $budget['season_id']);
            if ($counts['total'] > 0 && $counts['played'] * 2 >= $counts['total']) {
                $young = array();
                foreach ($players as $player) {
                    if ((int) $player['age'] <= 23 && (int) $player['lending_owner_id'] <= 0 && (int) $player['transfer_blocked_until'] <= $now) {
                        $young[] = $player;
                    }
                }
                usort($young, function ($a, $b) { return (int) $b['marktwert'] <=> (int) $a['marktwert']; });
                if (count($young)) {
                    $pick = $young[0];
                    $factor = 1.0;
                    $reason = 'training_club';
                }
            }
        }
        if ($pick === NULL) {
            return '';
        }
        $minimum = (int) (round((int) $pick['marktwert'] * $factor / 1000) * 1000);
        ComputerTransfersDataService::listPlayerWithMinimumBid($websoccer, $db, (int) $pick['id'], $minimum);
        return $reason;
    }

    // ================================================================ phase 3b: stadium targets, staff, scouting, youth

    /**
     * Target level per stadium type: repair (pitch 3) for everybody, improvement for bigger clubs.
     * Saving clubs only keep the pitch at 3.
     */
    public static function getStadiumTargets($size, $strategy) {
        $size = (int) $size;
        if ($strategy == 'sparkurs') {
            return array('pitch' => 3, 'seatsquality' => 0, 'vipquality' => 0, 'videowall' => 0);
        }
        if ($size >= 80) {
            return array('pitch' => 5, 'seatsquality' => 5, 'vipquality' => 5, 'videowall' => 4);
        }
        if ($size >= 60) {
            return array('pitch' => 4, 'seatsquality' => 4, 'vipquality' => 4, 'videowall' => 3);
        }
        if ($size >= 40) {
            return array('pitch' => 3, 'seatsquality' => 3, 'vipquality' => 3, 'videowall' => 2);
        }
        return array('pitch' => 3, 'seatsquality' => 0, 'vipquality' => 0, 'videowall' => 0);
    }

    /**
     * Staff roles that have an effect on a CPU club (no training, no loans): physio (recovery),
     * assistant manager (chemistry, style), youth coach (youth players), marketing manager (attendance).
     */
    private static function getWantedStaffRoles($size, $strategy) {
        $size = (int) $size;
        if ($strategy == 'sparkurs') {
            return ($size >= 30) ? array('physio') : array();
        }
        $roles = array();
        if ($size >= 30) {
            $roles[] = 'physio';
        }
        if ($size >= 45) {
            $roles[] = 'assistant_manager';
        }
        if ($size >= 55 || ($strategy == 'ausbildung' && $size >= 20)) {
            $roles[] = 'youth_coach';
        }
        if ($size >= 65) {
            $roles[] = 'marketing_manager';
        }
        return $roles;
    }

    /**
     * Hires the best affordable staff member for every wanted role (all staff together max. 6 % of the
     * income per match), dismisses roles that are no longer wanted. Salaries are paid per match by
     * ClubStaffDataService. Returns the number of changes.
     */
    private static function manageStaff(WebSoccer $websoccer, DbConnection $db, $teamId) {
        if (!class_exists('ClubStaffDataService') || !ClubStaffDataService::isEnabled($websoccer)) {
            return 0;
        }
        $budget = self::getBudgetStatus($websoccer, $db, $teamId);
        if (!$budget) {
            return 0;
        }
        $p = self::prefix($websoccer);
        $wanted = self::getWantedStaffRoles((int) $budget['club_size'], $budget['strategy']);
        $hired = array();
        $salarySum = 0;
        $result = $db->executeQuery("SELECT A.role, S.salary FROM {$p}_club_staff_assignment AS A INNER JOIN {$p}_club_staff AS S ON S.id = A.staff_id
            WHERE A.team_id = " . (int) $teamId);
        while ($row = $result->fetch_array()) {
            $hired[$row['role']] = (int) $row['salary'];
            $salarySum += (int) $row['salary'];
        }
        $result->free();

        $changes = 0;
        foreach ($hired as $role => $salary) {
            if (!in_array($role, $wanted, true)) {
                $db->executeQuery("DELETE FROM {$p}_club_staff_assignment WHERE team_id = " . (int) $teamId . " AND role = '"
                    . $db->connection->real_escape_string($role) . "'");
                $salarySum -= $salary;
                $changes++;
            }
        }
        $limit = (int) round(self::estimateIncomePerMatch($websoccer, $db, $teamId) * 0.06);
        foreach ($wanted as $role) {
            if (isset($hired[$role])) {
                continue;
            }
            $room = $limit - $salarySum;
            if ($room <= 0) {
                break;
            }
            $staff = self::fetchOne($db, "SELECT id, salary FROM {$p}_club_staff WHERE role = '" . $db->connection->real_escape_string($role) . "'
                AND active = '1' AND shady = '0' AND salary <= " . (int) $room . " ORDER BY level DESC, bonus DESC, salary ASC LIMIT 1");
            if (!$staff) {
                continue;
            }
            $db->queryInsert(array(
                'team_id' => (int) $teamId,
                'role' => $role,
                'staff_id' => (int) $staff['id'],
                'hired_date' => (int) $websoccer->getNowAsTimestamp()
            ), $p . '_club_staff_assignment');
            $salarySum += (int) $staff['salary'];
            $changes++;
        }
        return $changes;
    }

    private static function getWantedScoutingLevel($size, $strategy) {
        $size = (int) $size;
        if ($strategy == 'sparkurs') {
            return 0;
        }
        if ($strategy == 'ausbildung') {
            return ($size >= 50) ? 3 : 2;
        }
        if ($strategy == 'etabliert') {
            return ($size >= 40) ? 1 : 0;
        }
        return 1;
    }

    /**
     * CPU scouting department (same table and costs as for users). Build/upgrade one level at a time from the
     * youth pot while the account stays above the reserve. The scouting module charges the maintenance after
     * every match. Saving clubs close their department (no more maintenance). Returns TRUE on a change.
     */
    private static function manageScoutingDepartment(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $budget = self::getBudgetStatus($websoccer, $db, $teamId);
        if (!$budget) {
            return FALSE;
        }
        $p = self::prefix($websoccer);
        $wanted = self::getWantedScoutingLevel((int) $budget['club_size'], $budget['strategy']);
        $dept = self::fetchOne($db, "SELECT id, level, status FROM {$p}_scouting_department WHERE team_id = " . (int) $teamId . " ORDER BY id DESC LIMIT 1");
        $current = ($dept && $dept['status'] == '1') ? (int) $dept['level'] : 0;
        if ($wanted == 0) {
            if ($current > 0) {
                $db->queryUpdate(array('status' => '0', 'updated_date' => (int) $websoccer->getNowAsTimestamp()), $p . '_scouting_department', 'id = %d', (int) $dept['id']);
                return TRUE;
            }
            return FALSE;
        }
        if ($current >= $wanted) {
            return FALSE;
        }
        $next = self::fetchOne($db, "SELECT level, build_cost, maintenance_fee FROM {$p}_scouting_department_level WHERE level = " . ($current + 1) . " AND status = '1'");
        if (!$next) {
            return FALSE;
        }
        $cost = (int) $next['build_cost'];
        $team = self::fetchOne($db, "SELECT finanz_budget FROM {$p}_verein WHERE id = " . (int) $teamId);
        $reserve = self::getReserve($websoccer, self::getSalarySum($websoccer, $db, $teamId));
        if ($cost > (int) $budget['youth_available'] || (int) $team['finanz_budget'] - $cost < $reserve) {
            return FALSE;
        }
        BankAccountDataService::debitAmount($websoccer, $db, $teamId, $cost,
            ($current == 0) ? 'scouting_department_build_cost' : 'scouting_department_upgrade_cost', 'scouting_department');
        $now = (int) $websoccer->getNowAsTimestamp();
        if ($dept) {
            $db->queryUpdate(array('level' => (int) $next['level'], 'maintenance_fee' => (int) $next['maintenance_fee'], 'status' => '1', 'updated_date' => $now),
                $p . '_scouting_department', 'id = %d', (int) $dept['id']);
        } else {
            $db->queryInsert(array('team_id' => (int) $teamId, 'level' => (int) $next['level'], 'created_date' => $now, 'updated_date' => $now,
                'maintenance_fee' => (int) $next['maintenance_fee'], 'status' => '1'), $p . '_scouting_department');
        }
        self::forget($teamId);
        return TRUE;
    }

    /**
     * Level of the active scouting department of a CPU club (0 = none). Used for new CPU youth players.
     */
    public static function getYouthScoutingLevel(WebSoccer $websoccer, DbConnection $db, $teamId) {
        try {
            $row = self::fetchOne($db, "SELECT D.level FROM " . self::prefix($websoccer) . "_scouting_department AS D
                INNER JOIN " . self::prefix($websoccer) . "_verein AS T ON T.id = D.team_id
                WHERE D.team_id = " . (int) $teamId . " AND D.status = '1' AND (T.user_id IS NULL OR T.user_id <= 0) ORDER BY D.id DESC LIMIT 1");
            return $row ? max(0, min(3, (int) $row['level'])) : 0;
        } catch (Exception $e) {
            return 0;
        }
    }

    /**
     * Maximum a CPU club may pay for a youth player in mode live: youth pot left, account stays above the reserve.
     * Returns NULL when the economy is not live (old rules apply).
     */
    public static function getYouthBuyAllowance(WebSoccer $websoccer, DbConnection $db, $teamId) {
        if (!self::isLive($websoccer)) {
            return NULL;
        }
        $budget = self::getBudgetStatus($websoccer, $db, $teamId);
        if (!$budget) {
            return 0;
        }
        $team = self::fetchOne($db, "SELECT finanz_budget FROM " . self::prefix($websoccer) . "_verein WHERE id = " . (int) $teamId);
        $reserve = self::getReserve($websoccer, self::getSalarySum($websoccer, $db, $teamId));
        return max(0, min((int) $budget['youth_available'], (int) $team['finanz_budget'] - $reserve));
    }

    // ================================================================ admin overview

    public static function getBudgetOverview(WebSoccer $websoccer, DbConnection $db) {
        $p = self::prefix($websoccer);
        $rows = array();
        $result = $db->executeQuery("SELECT B.strategy, COUNT(*) AS clubs, SUM(B.expected_income) AS expected, SUM(B.budget_total) AS total,
                SUM(B.pot_salary) AS pot_salary, SUM(B.pot_transfer) AS pot_transfer, SUM(B.pot_infra) AS pot_infra, SUM(B.pot_youth) AS pot_youth,
                SUM(B.spent_transfer) AS spent_transfer, SUM(B.spent_infra) AS spent_infra, SUM(T.finanz_budget) AS cash,
                SUM(CASE WHEN T.finanz_budget < 0 THEN 1 ELSE 0 END) AS negative
            FROM {$p}_cpu_budget AS B INNER JOIN {$p}_verein AS T ON T.id = B.verein_id AND T.cpu_budget_season_id = B.season_id
            GROUP BY B.strategy ORDER BY B.strategy");
        while ($row = $result->fetch_array()) {
            $rows[] = $row;
        }
        $result->free();
        return $rows;
    }

    // ================================================================ match extras

    /**
     * Merchandising lump sum for a CPU home match (all competitions except friendlies), mode live only.
     */
    public static function creditHomeMatchMerchandising(WebSoccer $websoccer, DbConnection $db, $match) {
        if (!self::isLive($websoccer) || $match->type == 'Freundschaft' || $match->homeTeam->isNationalTeam) {
            return;
        }
        try {
            $teamId = (int) $match->homeTeam->id;
            if (!self::isComputerClub($websoccer, $db, $teamId)) {
                return;
            }
            $p = self::prefix($websoccer);
            $row = self::fetchOne($db, "SELECT M.zuschauer, T.fan_mood FROM {$p}_spiel AS M INNER JOIN {$p}_verein AS T ON T.id = " . $teamId
                . " WHERE M.id = " . (int) $match->id);
            if (!$row || (int) $row['zuschauer'] <= 0) {
                return;
            }
            $amount = (int) (round((int) $row['zuschauer'] * self::getMerchPerSpectator($websoccer) * (0.5 + (int) $row['fan_mood'] / 200) / 100) * 100);
            if ($amount > 0) {
                BankAccountDataService::creditAmount($websoccer, $db, $teamId, $amount, 'merchandising_stadium_revenue_subject', 'cpu_merchandising_sender');
            }
        } catch (Exception $e) {
            error_log('[ComputerEconomyManager] Merchandising Spiel ' . (int) $match->id . ': ' . $e->getMessage());
        }
    }
}
?>

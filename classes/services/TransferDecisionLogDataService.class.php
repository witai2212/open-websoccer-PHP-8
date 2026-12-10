<?php
// CM23 | 2026-10-12 | Revision 1 | Transfer-Entscheidungs-Log (Grundlage fuer Auswertung und spaeteres KI-Training)
// CM23 | 2026-12-09 | Revision 2 | Tabelle klein halten: Standard 0 Alternativen (vorher 8, = 87 % der Zeilen),
//                                  Aufbewahrung 90 Tage (vorher 180), Aufraeumen in Haeppchen statt in einem Rutsch.
//
// Ergaenzt cm23_transfer_audit (WAS wurde geboten) um den Entscheidungskontext (WARUM / WAS STAND ZUR WAHL):
//   cm23_transfer_decision            - eine Zeile je Entscheidung eines Clubs (CPU-Lauf pro Team bzw. User-Gebot):
//                                       Budget, Gehaltssumme, Kader je Position, Bedarf, Tabellenplatz, Zaehler
//   cm23_transfer_decision_candidate  - die Spieler dieser Entscheidung: alle Gebote und abgelehnten Gebote
//                                       plus eine Zufallsstichprobe der NICHT gewaehlten Alternativen,
//                                       jeweils mit den Spielerwerten zum Entscheidungszeitpunkt.
//
// Ablauf (CPU):  $ctx = begin(...);  record($ctx, $player, 'bid'|'bid_rejected'|'skip_*', ...);  commit(...)
// Ablauf (User): logUserBid(...) nach dem Speichern des Gebots.
//
// Das Logging darf den Transferablauf nie stoeren: alle Fehler werden geschluckt.
// Konfiguration (alle optional, config.inc.php):
//   transfer_decision_log_enabled          "1" (Standard) / "0"
//   transfer_decision_log_alternatives     Anzahl gespeicherter Alternativen je Entscheidung, Standard 0 (vorher 8)
//   transfer_decision_log_nobid_sample     % der CPU-Entscheidungen OHNE Gebot, die trotzdem geloggt werden, Standard 2
//   transfer_decision_log_retention_days   Aufbewahrung in Tagen, Standard 90 (0 = unbegrenzt)

class TransferDecisionLogDataService {

    const SOURCE_USER = 'user';
    const SOURCE_CPU_MAIN = 'cpu_main';
    const SOURCE_CPU_FORMATION = 'cpu_formation';

    const OUTCOME_BID = 'bid';
    const OUTCOME_BID_REJECTED = 'bid_rejected';
    const OUTCOME_NOT_CHOSEN = 'not_chosen';

    const DEFAULT_ALTERNATIVES = 0;
    const DEFAULT_NOBID_SAMPLE = 2;
    const DEFAULT_RETENTION_DAYS = 90;
    const CLEANUP_BATCH = 20000; // Zeilen je Tabelle und Aufraeum-Durchgang (kurze Sperren auf dem Shared Host)
    const CLEANUP_CHANCE = 200; // 1 von n Commits raeumt alte Zeilen auf

    private static $runId = 0;

    public static function isEnabled(WebSoccer $websoccer) {
        return self::getConfigInt($websoccer, 'transfer_decision_log_enabled', 1) !== 0;
    }

    /** Gemeinsame ID fuer alle Entscheidungen eines PHP-Laufs (Formation + Hauptlogik teilen sie). */
    public static function getRunId(WebSoccer $websoccer) {
        if (!self::$runId) {
            self::$runId = (int) $websoccer->getNowAsTimestamp();
        }
        return self::$runId;
    }

    /**
     * Startet eine Entscheidung. Gibt null zurueck, wenn das Log abgeschaltet ist;
     * record()/commit() akzeptieren null und tun dann nichts.
     *
     * $info (optional): active_offers, market_size, trait_needs (Anzahl), team_strength (CPU-intern)
     */
    public static function begin(WebSoccer $websoccer, DbConnection $db, $source, $clubId, $info = array()) {
        if (!self::isEnabled($websoccer)) return null;
        $ctx = new stdClass();
        $ctx->source = (string) $source;
        $ctx->clubId = (int) $clubId;
        $ctx->info = is_array($info) ? $info : array();
        $ctx->createdAt = (int) $websoccer->getNowAsTimestamp();
        $ctx->counters = array();
        $ctx->kept = array();
        $ctx->reservoir = array();
        $ctx->seen = 0;
        $ctx->maxAlternatives = max(0, self::getConfigInt($websoccer, 'transfer_decision_log_alternatives', self::DEFAULT_ALTERNATIVES));
        return $ctx;
    }

    /**
     * Haelt fest, was mit einem Spieler in dieser Entscheidung passiert ist.
     *  bid / bid_rejected   -> wird immer gespeichert
     *  alles andere         -> zaehlt mit und landet ggf. in der Alternativen-Stichprobe
     * $extra: trait_need_score, fit_score, reject_reason, amount, hand_money, salary, offer_id, is_raise
     */
    public static function record($ctx, $player, $outcome, $extra = array()) {
        if (!$ctx || !is_array($player) || empty($player['id'])) return;
        try {
            if ($outcome === self::OUTCOME_BID_REJECTED && isset($extra['reject_reason'])
                && $extra['reject_reason'] === 'already_leading') {
                // eigenes Gebot fuehrt schon - keine echte Entscheidung
                $outcome = 'skip_already_leading';
            }
            if (!isset($ctx->counters[$outcome])) $ctx->counters[$outcome] = 0;
            $ctx->counters[$outcome]++;

            $item = array('player' => $player, 'outcome' => $outcome, 'extra' => is_array($extra) ? $extra : array());
            if ($outcome === self::OUTCOME_BID || $outcome === self::OUTCOME_BID_REJECTED) {
                $ctx->kept[] = $item;
                return;
            }
            // Reservoir-Stichprobe: jede Alternative hat dieselbe Chance, unabhaengig von der Reihenfolge
            if ($ctx->maxAlternatives < 1) return;
            $ctx->seen++;
            if (count($ctx->reservoir) < $ctx->maxAlternatives) {
                $ctx->reservoir[] = $item;
            } else {
                $j = mt_rand(0, $ctx->seen - 1);
                if ($j < $ctx->maxAlternatives) $ctx->reservoir[$j] = $item;
            }
        } catch (Exception $e) {
        }
    }

    /** Schreibt die Entscheidung. Gibt die decision_id zurueck (0 = nicht geloggt). */
    public static function commit(WebSoccer $websoccer, DbConnection $db, $ctx, $forceLog = false) {
        if (!$ctx) return 0;
        try {
            if (!$forceLog && !count($ctx->kept)) {
                $sample = self::getConfigInt($websoccer, 'transfer_decision_log_nobid_sample', self::DEFAULT_NOBID_SAMPLE);
                if ($sample <= 0 || mt_rand(1, 100) > $sample) return 0;
            }
            $p = $websoccer->getConfig('db_prefix');
            $club = self::loadClubContext($websoccer, $db, $ctx->clubId);

            $c = $ctx->counters;
            $bids = isset($c['bid']) ? $c['bid'] : 0;
            $rejected = isset($c['bid_rejected']) ? $c['bid_rejected'] : 0;
            $total = array_sum($c);

            $columns = array(
                'run_id'            => self::getRunId($websoccer),
                'created_at'        => $ctx->createdAt,
                'source'            => $ctx->source,
                'club_id'           => $ctx->clubId,
                'user_id'           => $club['user_id'],
                'is_cpu'            => $club['user_id'] > 0 ? 0 : 1,
                'league_id'         => $club['league_id'],
                'table_rank'        => $club['table_rank'],
                'budget'            => $club['budget'],
                'salary_sum'        => $club['salary_sum'],
                'committed_bids'    => $club['committed_bids'],
                'squad_size'        => $club['squad_size'],
                'squad_strength'    => $club['squad_strength'],
                'squad_avg_age'     => $club['squad_avg_age'],
                'cnt_gk'            => $club['cnt']['Torwart'],
                'cnt_def'           => $club['cnt']['Abwehr'],
                'cnt_mid'           => $club['cnt']['Mittelfeld'],
                'cnt_fw'            => $club['cnt']['Sturm'],
                'needs'             => $club['needs'],
                'trait_needs'       => isset($ctx->info['trait_needs']) ? (int) $ctx->info['trait_needs'] : 0,
                'active_offers'     => isset($ctx->info['active_offers']) ? (int) $ctx->info['active_offers'] : 0,
                'market_size'       => isset($ctx->info['market_size']) ? (int) $ctx->info['market_size'] : 0,
                'n_evaluated'       => $total,
                'n_bids'            => $bids,
                'n_bid_rejected'    => $rejected,
                'n_skip_position'   => isset($c['skip_position']) ? $c['skip_position'] : 0,
                'n_skip_strength'   => isset($c['skip_strength']) ? $c['skip_strength'] : 0,
                'n_skip_limit'      => (isset($c['skip_team_offer_limit']) ? $c['skip_team_offer_limit'] : 0)
                                     + (isset($c['skip_player_offer_limit']) ? $c['skip_player_offer_limit'] : 0),
            );
            $db->queryInsert(self::stringify($columns), $p . '_transfer_decision');
            $decisionId = (int) $db->getLastInsertedId();
            if ($decisionId < 1) return 0;

            $items = array_merge($ctx->kept, $ctx->reservoir);
            if (count($items)) {
                $market = self::loadMarketState($websoccer, $db, $items, $ctx->clubId);
                foreach ($items as $item) {
                    $row = self::buildCandidateRow($websoccer, $decisionId, $ctx, $item, $market);
                    $db->queryInsert(self::stringify($row), $p . '_transfer_decision_candidate');
                }
            }

            if (mt_rand(1, self::CLEANUP_CHANCE) === 1) {
                self::cleanup($websoccer, $db);
            }
            return $decisionId;
        } catch (Exception $e) {
            return 0;
        }
    }

    /**
     * User-Gebot: Kontext + gewaehlter Spieler + Stichprobe gleichwertiger Alternativen,
     * die zum selben Zeitpunkt auf dem Markt waren (gleiche Position).
     */
    public static function logUserBid(WebSoccer $websoccer, DbConnection $db, $clubId, $playerId, $offerId, $bid, $isRaise) {
        if (!self::isEnabled($websoccer)) return 0;
        try {
            $p = $websoccer->getConfig('db_prefix');
            $now = (int) $websoccer->getNowAsTimestamp();
            $result = $db->executeQuery("SELECT * FROM ". $p ."_spieler WHERE id = ". (int) $playerId);
            $player = $result->fetch_assoc();
            $result->free();
            if (!$player) return 0;

            $ctx = self::begin($websoccer, $db, self::SOURCE_USER, $clubId, array(
                'active_offers' => self::countClubOffers($websoccer, $db, $clubId),
                'market_size'   => self::countMarket($websoccer, $db),
            ));
            if (!$ctx) return 0;

            self::record($ctx, $player, self::OUTCOME_BID, array(
                'amount'     => isset($bid['amount']) ? (int) $bid['amount'] : 0,
                'hand_money' => isset($bid['handmoney']) ? (int) $bid['handmoney'] : 0,
                'salary'     => isset($bid['contract_salary']) ? (int) $bid['contract_salary'] : 0,
                'offer_id'   => (int) $offerId,
                'is_raise'   => $isRaise ? 1 : 0,
            ));

            if ($ctx->maxAlternatives > 0) {
                $result = $db->executeQuery("SELECT * FROM ". $p ."_spieler
                    WHERE transfermarkt = '1' AND transfer_ende > ". $now ."
                      AND transfer_blocked_until <= ". $now ."
                      AND id <> ". (int) $playerId ."
                      AND (verein_id IS NULL OR verein_id <> ". (int) $clubId .")
                      AND position = '". str_replace("'", "''", (string) $player['position']) ."'
                    LIMIT 300");
                $alternatives = array();
                while ($row = $result->fetch_assoc()) $alternatives[] = $row;
                $result->free();
                shuffle($alternatives);
                foreach ($alternatives as $alt) {
                    self::record($ctx, $alt, self::OUTCOME_NOT_CHOSEN);
                }
            }
            return self::commit($websoccer, $db, $ctx, true);
        } catch (Exception $e) {
            return 0;
        }
    }

    // ------------------------------------------------------------------

    private static function buildCandidateRow(WebSoccer $websoccer, $decisionId, $ctx, $item, $market) {
        $pl = $item['player'];
        $ex = $item['extra'];
        $pid = (int) $pl['id'];
        $m = isset($market['players'][$pid]) ? $market['players'][$pid] : array('offers' => 0, 'best_fee' => 0, 'best_package' => 0);
        $sellerClub = isset($pl['verein_id']) ? (int) $pl['verein_id'] : 0;
        $sellerUser = ($sellerClub > 0 && isset($market['seller_users'][$sellerClub])) ? (int) $market['seller_users'][$sellerClub] : 0;
        $strength = (self::f($pl, 'w_technik') + self::f($pl, 'w_staerke') + self::f($pl, 'w_kondition') + self::f($pl, 'w_frische')) / 4;
        $auctionEnd = isset($pl['transfer_ende']) ? (int) $pl['transfer_ende'] : 0;

        return array(
            'decision_id'        => $decisionId,
            'created_at'         => $ctx->createdAt,
            'player_id'          => $pid,
            'outcome'            => (string) $item['outcome'],
            'reject_reason'      => isset($ex['reject_reason']) ? (string) $ex['reject_reason'] : '',
            'is_chosen'          => $item['outcome'] === self::OUTCOME_BID ? 1 : 0,
            'is_raise'           => !empty($ex['is_raise']) ? 1 : 0,
            'seller_club_id'     => $sellerClub,
            'seller_is_cpu'      => ($sellerClub > 0 && $sellerUser < 1) ? 1 : 0,
            'is_free_agent'      => $sellerClub > 0 ? 0 : 1,
            'position'           => isset($pl['position']) ? (string) $pl['position'] : '',
            'position_main'      => isset($pl['position_main']) ? (string) $pl['position_main'] : '',
            'age'                => isset($pl['age']) ? (int) $pl['age'] : 0,
            'strength'           => round($strength, 2),
            'w_staerke'          => (int) self::f($pl, 'w_staerke'),
            'w_technik'          => (int) self::f($pl, 'w_technik'),
            'w_kondition'        => (int) self::f($pl, 'w_kondition'),
            'w_frische'          => (int) self::f($pl, 'w_frische'),
            'w_talent'           => (int) self::f($pl, 'w_talent'),
            'note_avg'           => round(self::f($pl, 'note_schnitt'), 2),
            'season_matches'     => (int) self::f($pl, 'sa_spiele'),
            'market_value'       => (int) self::f($pl, 'marktwert'),
            'min_bid'            => (int) self::f($pl, 'transfer_mindestgebot'),
            'salary_current'     => (int) self::f($pl, 'vertrag_gehalt'),
            'contract_left'      => (int) self::f($pl, 'vertrag_spiele'),
            'auction_left_sec'   => $auctionEnd > 0 ? max(0, $auctionEnd - $ctx->createdAt) : 0,
            'competing_offers'   => (int) $m['offers'],
            'competing_best_fee' => (int) $m['best_fee'],
            'competing_best_pkg' => (int) $m['best_package'],
            'trait_need_score'   => isset($ex['trait_need_score']) ? (int) $ex['trait_need_score'] : 0,
            'fit_score'          => isset($ex['fit_score']) ? (int) $ex['fit_score'] : 0,
            'bid_amount'         => isset($ex['amount']) ? (int) $ex['amount'] : 0,
            'bid_hand_money'     => isset($ex['hand_money']) ? (int) $ex['hand_money'] : 0,
            'bid_salary'         => isset($ex['salary']) ? (int) $ex['salary'] : 0,
            'offer_id'           => isset($ex['offer_id']) ? (int) $ex['offer_id'] : 0,
        );
    }

    /** Konkurrenz-Gebote ANDERER Clubs + Besitzer der Verkaeufer-Clubs, je eine Abfrage. */
    private static function loadMarketState(WebSoccer $websoccer, DbConnection $db, $items, $clubId) {
        $p = $websoccer->getConfig('db_prefix');
        $playerIds = array();
        $clubIds = array();
        foreach ($items as $it) {
            $playerIds[(int) $it['player']['id']] = true;
            $sc = isset($it['player']['verein_id']) ? (int) $it['player']['verein_id'] : 0;
            if ($sc > 0) $clubIds[$sc] = true;
        }
        $state = array('players' => array(), 'seller_users' => array());
        if (count($playerIds)) {
            $result = $db->executeQuery("SELECT spieler_id, COUNT(*) AS offers,
                    MAX(COALESCE(abloese, 0)) AS best_fee,
                    MAX(handgeld + vertrag_spiele * vertrag_gehalt) AS best_package
                FROM ". $p ."_transfer_angebot
                WHERE spieler_id IN (". implode(',', array_keys($playerIds)) .")
                  AND verein_id <> ". (int) $clubId ."
                GROUP BY spieler_id");
            while ($row = $result->fetch_assoc()) {
                $state['players'][(int) $row['spieler_id']] = array(
                    'offers' => (int) $row['offers'], 'best_fee' => (int) $row['best_fee'], 'best_package' => (int) $row['best_package']);
            }
            $result->free();
        }
        if (count($clubIds)) {
            $result = $db->executeQuery("SELECT id, COALESCE(user_id, 0) AS user_id FROM ". $p ."_verein
                WHERE id IN (". implode(',', array_keys($clubIds)) .")");
            while ($row = $result->fetch_assoc()) {
                $state['seller_users'][(int) $row['id']] = (int) $row['user_id'];
            }
            $result->free();
        }
        return $state;
    }

    /**
     * Club-Kontext, fuer User und CPU nach denselben Regeln berechnet
     * (damit beide Seiten im Training vergleichbar sind).
     */
    private static function loadClubContext(WebSoccer $websoccer, DbConnection $db, $clubId) {
        $p = $websoccer->getConfig('db_prefix');
        $clubId = (int) $clubId;
        $ctx = array('user_id' => 0, 'league_id' => 0, 'table_rank' => 0, 'budget' => 0, 'salary_sum' => 0,
            'committed_bids' => 0, 'squad_size' => 0, 'squad_strength' => 0, 'squad_avg_age' => 0,
            'cnt' => array('Torwart' => 0, 'Abwehr' => 0, 'Mittelfeld' => 0, 'Sturm' => 0), 'needs' => '');

        $result = $db->executeQuery("SELECT COALESCE(user_id, 0) AS user_id, COALESCE(liga_id, 0) AS liga_id,
                COALESCE(platz, 0) AS platz, finanz_budget
            FROM ". $p ."_verein WHERE id = ". $clubId);
        $row = $result->fetch_assoc();
        $result->free();
        if ($row) {
            $ctx['user_id'] = (int) $row['user_id'];
            $ctx['league_id'] = (int) $row['liga_id'];
            $ctx['table_rank'] = (int) $row['platz'];
            $ctx['budget'] = (int) $row['finanz_budget'];
        }

        $result = $db->executeQuery("SELECT position, COUNT(*) AS cnt, SUM(vertrag_gehalt) AS salary,
                SUM((w_technik + w_staerke + w_kondition + w_frische) / 4.0) AS strength_sum,
                SUM(COALESCE(age, 0)) AS age_sum
            FROM ". $p ."_spieler WHERE verein_id = ". $clubId ." AND status = '1'
            GROUP BY position");
        $strengthSum = 0;
        $ageSum = 0;
        while ($row = $result->fetch_assoc()) {
            $pos = (string) $row['position'];
            if (isset($ctx['cnt'][$pos])) $ctx['cnt'][$pos] = (int) $row['cnt'];
            $ctx['squad_size'] += (int) $row['cnt'];
            $ctx['salary_sum'] += (int) $row['salary'];
            $strengthSum += (float) $row['strength_sum'];
            $ageSum += (float) $row['age_sum'];
        }
        $result->free();
        if ($ctx['squad_size'] > 0) {
            $ctx['squad_strength'] = round($strengthSum / $ctx['squad_size'], 2);
            $ctx['squad_avg_age'] = round($ageSum / $ctx['squad_size'], 1);
        }

        $result = $db->executeQuery("SELECT COALESCE(SUM(COALESCE(abloese, 0) + handgeld), 0) AS committed
            FROM ". $p ."_transfer_angebot WHERE verein_id = ". $clubId ." AND ishighest = '1'");
        $row = $result->fetch_assoc();
        $result->free();
        $ctx['committed_bids'] = $row ? (int) $row['committed'] : 0;

        // gleiche Kadertiefe wie ComputerTransfersDataService::getSquadDepthTargets()
        $targets = array('Torwart' => 2, 'Abwehr' => 7, 'Mittelfeld' => 7, 'Sturm' => 4);
        $needs = array();
        foreach ($targets as $pos => $min) {
            if ($ctx['cnt'][$pos] < $min) $needs[] = $pos . ':' . ($min - $ctx['cnt'][$pos]);
        }
        $ctx['needs'] = implode(',', $needs);
        return $ctx;
    }

    private static function countClubOffers(WebSoccer $websoccer, DbConnection $db, $clubId) {
        $result = $db->executeQuery("SELECT COUNT(*) AS c FROM ". $websoccer->getConfig('db_prefix') ."_transfer_angebot
            WHERE verein_id = ". (int) $clubId);
        $row = $result->fetch_assoc();
        $result->free();
        return $row ? (int) $row['c'] : 0;
    }

    private static function countMarket(WebSoccer $websoccer, DbConnection $db) {
        $result = $db->executeQuery("SELECT COUNT(*) AS c FROM ". $websoccer->getConfig('db_prefix') ."_spieler
            WHERE transfermarkt = '1' AND transfer_ende > ". (int) $websoccer->getNowAsTimestamp());
        $row = $result->fetch_assoc();
        $result->free();
        return $row ? (int) $row['c'] : 0;
    }

    private static function cleanup(WebSoccer $websoccer, DbConnection $db) {
        $days = self::getConfigInt($websoccer, 'transfer_decision_log_retention_days', self::DEFAULT_RETENTION_DAYS);
        if ($days <= 0) return;
        $p = $websoccer->getConfig('db_prefix');
        $cutoff = (int) $websoccer->getNowAsTimestamp() - $days * 86400;
        // in Haeppchen: ein grosser DELETE wuerde die Tabelle lange sperren und auf dem Shared Host abbrechen
        $db->executeQuery("DELETE FROM ". $p ."_transfer_decision_candidate WHERE created_at < ". $cutoff ." ORDER BY created_at LIMIT ". self::CLEANUP_BATCH);
        $db->executeQuery("DELETE FROM ". $p ."_transfer_decision WHERE created_at < ". $cutoff ." ORDER BY created_at LIMIT ". self::CLEANUP_BATCH);
    }

    private static function f($row, $key) {
        return (isset($row[$key]) && is_numeric($row[$key])) ? (float) $row[$key] : 0.0;
    }

    /** queryInsert laesst leere Strings weg -> 0 als '0' uebergeben. */
    private static function stringify($columns) {
        $out = array();
        foreach ($columns as $k => $v) {
            $out[$k] = (string) $v;
        }
        return $out;
    }

    private static function getConfigInt(WebSoccer $websoccer, $name, $default) {
        try {
            $v = $websoccer->getConfig($name);
            if ($v === null || $v === '' || !is_numeric($v)) return (int) $default;
            return (int) $v;
        } catch (Exception $e) {
            return (int) $default;
        }
    }
}

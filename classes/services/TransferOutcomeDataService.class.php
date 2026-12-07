<?php
// CM23 | 2026-10-12 | Revision 1 | Transfer-Ergebnis: War ein Kauf gut?
//
// Bewertet jeden Transfer (cm23_transfer) nach drei Kriterien und schreibt das Ergebnis in cm23_transfer_outcome:
//   Einsatz (40 %)  gespielte Minuten / (Pflichtspiele des Vereins x 90)
//   Note    (30 %)  Notenschnitt des Spielers im Vergleich zu seinen Mitspielern in denselben Spielen
//                   (Schulnoten: kleiner = besser; 1 Note besser als das Team = volle Punktzahl)
//   Wert    (30 %)  Marktwert am Ende des Zeitraums gegenueber dem bezahlten Preis (Abloese + Handgeld)
// Zeitraum: die ersten N Pflichtspiele des kaufenden Vereins nach dem Wechsel (Standard 30), endet frueher,
// wenn der Spieler den Verein verlaesst; spaetestens nach 365 Tagen. Bis dahin status = 'open' und taeglich neu
// berechnet, danach 'final' (Marktwert-Endstand wird dann eingefroren).
//
// Funktioniert auch rueckwirkend: Einsatz und Note kommen aus cm23_spiel_berechnung (ab 02/2025).
// Preis und Marktwert beim Wechsel kommen aus cm23_transfer_audit (ab 28.09.2026), sonst ohne Wert-Teil.
//
// Konfiguration (optional, config.inc.php):
//   transfer_outcome_enabled         "1" / "0"
//   transfer_outcome_matches         Bewertungszeitraum in Pflichtspielen, Standard 30
//   transfer_outcome_batch           Transfers je Aufruf, Standard 200
//   transfer_outcome_weights         "40,30,30" (Einsatz, Note, Wert)

class TransferOutcomeDataService {

    const DEFAULT_MATCHES = 30;
    const DEFAULT_BATCH = 200;
    const MAX_DAYS = 365;
    const REEVALUATE_SECONDS = 86400;
    const MIN_APPEARANCES_FOR_NOTE = 3;

    /**
     * Ein Aufruf: neue Transfers anlegen, faellige offene neu bewerten.
     * @return array counts (created, evaluated, finalized)
     */
    public static function process(WebSoccer $websoccer, DbConnection $db) {
        $stats = array('created' => 0, 'evaluated' => 0, 'finalized' => 0);
        if (self::getConfigInt($websoccer, 'transfer_outcome_enabled', 1) === 0) return $stats;
        $batch = max(1, self::getConfigInt($websoccer, 'transfer_outcome_batch', self::DEFAULT_BATCH));

        $stats['created'] = self::createMissing($websoccer, $db, $batch);

        $p = $websoccer->getConfig('db_prefix');
        $due = (int) $websoccer->getNowAsTimestamp() - self::REEVALUATE_SECONDS;
        $result = $db->executeQuery("SELECT * FROM ". $p ."_transfer_outcome
            WHERE status = 'open' AND evaluated_at < ". $due ."
            ORDER BY evaluated_at ASC, id ASC LIMIT ". $batch);
        $rows = array();
        while ($row = $result->fetch_assoc()) $rows[] = $row;
        $result->free();

        foreach ($rows as $row) {
            try {
                $final = self::evaluate($websoccer, $db, $row);
                $stats['evaluated']++;
                if ($final) $stats['finalized']++;
            } catch (Exception $e) {
                // eine kaputte Zeile darf den Rest nicht aufhalten: als ausgewertet markieren, morgen erneut
                $db->executeQuery("UPDATE ". $p ."_transfer_outcome SET evaluated_at = ". (int) $websoccer->getNowAsTimestamp()
                    ." WHERE id = ". (int) $row['id']);
            }
        }
        return $stats;
    }

    /** Legt fuer noch nicht erfasste Transfers die Basiszeile an (Preis, Marktwert und Spielerwerte beim Wechsel). */
    private static function createMissing(WebSoccer $websoccer, DbConnection $db, $batch) {
        $p = $websoccer->getConfig('db_prefix');
        $result = $db->executeQuery("SELECT T.* FROM ". $p ."_transfer AS T
            LEFT JOIN ". $p ."_transfer_outcome AS O ON O.transfer_id = T.id
            WHERE O.id IS NULL
            ORDER BY T.id ASC LIMIT ". (int) $batch);
        $transfers = array();
        while ($row = $result->fetch_assoc()) $transfers[] = $row;
        $result->free();

        $created = 0;
        foreach ($transfers as $t) {
            $transferId = (int) $t['id'];
            $playerId = (int) $t['spieler_id'];
            $buyer = (int) $t['buyer_club_id'];
            $date = (int) $t['datum'];
            $bidId = (int) $t['bid_id'];

            $row = array(
                'transfer_id' => $transferId,
                'player_id' => $playerId,
                'buyer_club_id' => $buyer,
                'buyer_is_cpu' => ((int) $t['buyer_user_id'] > 0) ? 0 : 1,
                'seller_club_id' => (int) $t['seller_club_id'],
                'transfer_date' => $date,
                'status' => ($buyer > 0 && $playerId > 0 && $date > 0) ? 'open' : 'skip',
                'evaluated_at' => 0,
            );

            // Preis + Marktwert beim Wechsel: Zuschlag aus dem Audit, sonst Direkttransfer-Betrag
            $price = null;
            if ($bidId > 0) {
                $r = $db->executeQuery("SELECT amount, hand_money, contract_salary, market_value
                    FROM ". $p ."_transfer_audit
                    WHERE offer_id = ". $bidId ." AND event = 'AUCTION_RESOLVED' AND is_winner = 1
                    ORDER BY id DESC LIMIT 1");
                $a = $r->fetch_assoc();
                $r->free();
                if ($a) {
                    $row['price_fee'] = (int) $a['amount'];
                    $row['price_hand_money'] = (int) $a['hand_money'];
                    $row['contract_salary'] = (int) $a['contract_salary'];
                    $row['mv_at_transfer'] = (int) $a['market_value'];
                    $price = (int) $a['amount'] + (int) $a['hand_money'];
                    $row['price_source'] = 'audit';
                }
            }
            if ($price === null && (int) $t['directtransfer_amount'] > 0) {
                $row['price_fee'] = (int) $t['directtransfer_amount'];
                $row['price_hand_money'] = 0;
                $price = (int) $t['directtransfer_amount'];
                $row['price_source'] = 'direct';
            }
            if ($price !== null) $row['price_total'] = $price;
            if (!isset($row['mv_at_transfer'])) {
                $r = $db->executeQuery("SELECT marktwert FROM ". $p ."_spieler_marktwert_historie
                    WHERE spieler_id = ". $playerId ." AND snapshot_date <= '". date('Y-m-d', $date) ."'
                    ORDER BY snapshot_date DESC LIMIT 1");
                $m = $r->fetch_assoc();
                $r->free();
                if ($m) $row['mv_at_transfer'] = (int) $m['marktwert'];
            }

            // Spielerwerte beim Wechsel: letzter Spielbericht davor (rueckwirkend verfuegbar)
            $r = $db->executeQuery("SELECT B.age, B.w_staerke, B.w_technik, B.w_kondition, B.w_frische, B.w_talent, B.position_main
                FROM ". $p ."_spiel_berechnung AS B
                INNER JOIN ". $p ."_spiel AS S ON S.id = B.spiel_id
                WHERE B.spieler_id = ". $playerId ." AND S.datum < ". $date ."
                ORDER BY S.datum DESC LIMIT 1");
            $b = $r->fetch_assoc();
            $r->free();
            if ($b) {
                $row['age_at_transfer'] = (int) $b['age'];
                $row['strength_at_transfer'] = round(((float) $b['w_staerke'] + (float) $b['w_technik']
                    + (float) $b['w_kondition'] + (float) $b['w_frische']) / 4, 2);
                $row['talent_at_transfer'] = (int) $b['w_talent'];
                $row['position_main'] = (string) $b['position_main'];
            }

            // Verknuepfung zum Entscheidungs-Log (falls vorhanden)
            if ($bidId > 0) {
                try {
                    $r = $db->executeQuery("SELECT id FROM ". $p ."_transfer_decision_candidate
                        WHERE offer_id = ". $bidId ." AND is_chosen = 1 ORDER BY id DESC LIMIT 1");
                    $c = $r->fetch_assoc();
                    $r->free();
                    if ($c) $row['decision_candidate_id'] = (int) $c['id'];
                } catch (Exception $e) {
                    // Entscheidungs-Log noch nicht angelegt
                }
            }

            self::insertRow($db, $p . '_transfer_outcome', $row);
            $created++;
        }
        return $created;
    }

    /** Berechnet Kennzahlen und Score. @return bool true, wenn die Zeile jetzt final ist */
    public static function evaluate(WebSoccer $websoccer, DbConnection $db, $o) {
        $p = $websoccer->getConfig('db_prefix');
        $now = (int) $websoccer->getNowAsTimestamp();
        $id = (int) $o['id'];
        $playerId = (int) $o['player_id'];
        $club = (int) $o['buyer_club_id'];
        $start = (int) $o['transfer_date'];
        $horizon = max(1, self::getConfigInt($websoccer, 'transfer_outcome_matches', self::DEFAULT_MATCHES));

        // 1) Zeitraum-Ende: Abgang (naechster Transfer oder nicht mehr im Verein), N. Pflichtspiel, 365 Tage, jetzt
        $end = min($now, $start + self::MAX_DAYS * 86400);
        $left = 0;
        $r = $db->executeQuery("SELECT MIN(datum) AS d FROM ". $p ."_transfer
            WHERE spieler_id = ". $playerId ." AND datum > ". $start ." AND id <> ". (int) $o['transfer_id']);
        $next = $r->fetch_assoc();
        $r->free();
        if ($next && (int) $next['d'] > 0 && (int) $next['d'] < $end) {
            $end = (int) $next['d'];
            $left = 1;
        }
        $r = $db->executeQuery("SELECT verein_id, marktwert, status FROM ". $p ."_spieler WHERE id = ". $playerId);
        $player = $r->fetch_assoc();
        $r->free();
        if (!$left && (!$player || (int) $player['verein_id'] !== $club)) {
            // Spieler weg ohne Transfer (entlassen, Vertragsende, geloescht): Ende = letzter Einsatz fuer den Club
            $left = 1;
            $r = $db->executeQuery("SELECT MAX(S.datum) AS d FROM ". $p ."_spiel_berechnung AS B
                INNER JOIN ". $p ."_spiel AS S ON S.id = B.spiel_id
                WHERE B.spieler_id = ". $playerId ." AND B.team_id = ". $club ." AND S.datum > ". $start);
            $last = $r->fetch_assoc();
            $r->free();
            $end = ($last && (int) $last['d'] > 0) ? min($end, (int) $last['d']) : $start;
        }

        $matchFilter = "S.berechnet = '1' AND S.spieltyp <> 'Freundschaft'";
        $clubFilter = "(S.home_verein = ". $club ." OR S.gast_verein = ". $club .")";

        // N. Pflichtspiel des Clubs nach dem Wechsel begrenzt den Zeitraum
        $reachedHorizon = 0;
        $r = $db->executeQuery("SELECT S.datum FROM ". $p ."_spiel AS S
            WHERE ". $clubFilter ." AND ". $matchFilter ." AND S.datum > ". $start ." AND S.datum <= ". $end ."
            ORDER BY S.datum ASC, S.id ASC LIMIT ". ($horizon - 1) .", 1");
        $nth = $r->fetch_assoc();
        $r->free();
        if ($nth) {
            $end = (int) $nth['datum'];
            $reachedHorizon = 1;
        }

        // 2) Pflichtspiele des Clubs im Zeitraum
        $r = $db->executeQuery("SELECT COUNT(*) AS c FROM ". $p ."_spiel AS S
            WHERE ". $clubFilter ." AND ". $matchFilter ." AND S.datum > ". $start ." AND S.datum <= ". $end);
        $cm = $r->fetch_assoc();
        $r->free();
        $clubMatches = $cm ? (int) $cm['c'] : 0;

        // 3) Einsaetze, Minuten, Note des Spielers und Teamnote in denselben Spielen
        $r = $db->executeQuery("SELECT COUNT(*) AS apps, COALESCE(SUM(B.minuten_gespielt), 0) AS mins,
                AVG(B.note) AS note, COALESCE(SUM(B.tore), 0) AS goals
            FROM ". $p ."_spiel_berechnung AS B
            INNER JOIN ". $p ."_spiel AS S ON S.id = B.spiel_id
            WHERE B.spieler_id = ". $playerId ." AND B.team_id = ". $club ." AND B.minuten_gespielt > 0
              AND ". $matchFilter ." AND S.datum > ". $start ." AND S.datum <= ". $end);
        $pl = $r->fetch_assoc();
        $r->free();
        $apps = $pl ? (int) $pl['apps'] : 0;
        $minutes = $pl ? (int) $pl['mins'] : 0;
        $note = ($pl && $apps > 0) ? round((float) $pl['note'], 2) : null;

        $teamNote = null;
        if ($apps > 0) {
            $r = $db->executeQuery("SELECT AVG(T.note) AS note FROM ". $p ."_spiel_berechnung AS T
                WHERE T.team_id = ". $club ." AND T.spieler_id <> ". $playerId ." AND T.minuten_gespielt > 0
                  AND T.spiel_id IN (SELECT B.spiel_id FROM ". $p ."_spiel_berechnung AS B
                      INNER JOIN ". $p ."_spiel AS S ON S.id = B.spiel_id
                      WHERE B.spieler_id = ". $playerId ." AND B.team_id = ". $club ." AND B.minuten_gespielt > 0
                        AND ". $matchFilter ." AND S.datum > ". $start ." AND S.datum <= ". $end .")");
            $tn = $r->fetch_assoc();
            $r->free();
            if ($tn && $tn['note'] !== null) $teamNote = round((float) $tn['note'], 2);
        }

        // 4) Marktwert am Ende des Zeitraums:
        //    - Ende liegt (fast) jetzt und Spieler noch im Club: aktueller Marktwert
        //    - Spieler weg und schon frueher bewertet: zuletzt im Club gesehener Wert bleibt
        //    - sonst (rueckwirkend): Historie zum Zeitpunkt des Endes, ohne Historie kein Wert-Teil
        $storedMv = (isset($o['mv_end']) && $o['mv_end'] !== null && $o['mv_end'] !== '' && (int) $o['evaluated_at'] > 0)
            ? (int) $o['mv_end'] : null;
        $mvEnd = null;
        if ($left && $storedMv !== null) {
            $mvEnd = $storedMv;
        } elseif ($now - $end <= 2 * 86400 && $player && is_numeric($player['marktwert'])) {
            $mvEnd = (int) $player['marktwert'];
        } else {
            $r = $db->executeQuery("SELECT marktwert FROM ". $p ."_spieler_marktwert_historie
                WHERE spieler_id = ". $playerId ." AND snapshot_date <= '". date('Y-m-d', $end) ."'
                  AND snapshot_date >= '". date('Y-m-d', $start) ."'
                ORDER BY snapshot_date DESC LIMIT 1");
            $h = $r->fetch_assoc();
            $r->free();
            if ($h) $mvEnd = (int) $h['marktwert'];
        }

        // 5) Teil-Scores (0..1) und Gesamtscore
        $usage = $clubMatches > 0 ? min(1, $minutes / ($clubMatches * 90)) : null;
        $noteRel = ($note !== null && $teamNote !== null && $apps >= self::MIN_APPEARANCES_FOR_NOTE)
            ? round($teamNote - $note, 2) : null;
        $noteScore = $noteRel !== null ? max(0, min(1, 0.5 + $noteRel)) : null;

        $price = (isset($o['price_total']) && $o['price_total'] !== null && $o['price_total'] !== '') ? (int) $o['price_total'] : null;
        $mvStart = (isset($o['mv_at_transfer']) && $o['mv_at_transfer'] !== null && $o['mv_at_transfer'] !== '') ? (int) $o['mv_at_transfer'] : null;
        $valueScore = null;
        $valueRatio = null;
        if ($price !== null && $mvEnd !== null) {
            $base = max($price, (int) $mvStart, 1);
            $valueScore = max(0, min(1, 0.5 + 0.5 * ($mvEnd - $price) / $base));
            $valueRatio = $price > 0 ? round($mvEnd / $price, 3) : null;
        }

        $weights = self::getWeights($websoccer);
        $sum = 0;
        $wsum = 0;
        foreach (array(array($usage, $weights[0]), array($noteScore, $weights[1]), array($valueScore, $weights[2])) as $part) {
            if ($part[0] === null) continue;
            $sum += $part[0] * $part[1];
            $wsum += $part[1];
        }
        $score = $wsum > 0 ? round(100 * $sum / $wsum, 1) : null;

        $final = ($reachedHorizon || $left || $now >= $start + self::MAX_DAYS * 86400) ? 1 : 0;

        $set = array(
            'evaluated_at' => $now,
            'window_end' => $end,
            'left_club' => $left,
            'club_matches' => $clubMatches,
            'appearances' => $apps,
            'minutes' => $minutes,
            'goals' => $pl ? (int) $pl['goals'] : 0,
            'avg_note' => $note,
            'team_avg_note' => $teamNote,
            'note_vs_team' => $noteRel,
            'mv_end' => $mvEnd,
            'value_ratio' => $valueRatio,
            'usage_score' => $usage !== null ? round($usage, 3) : null,
            'note_score' => $noteScore !== null ? round($noteScore, 3) : null,
            'value_score' => $valueScore !== null ? round($valueScore, 3) : null,
            'score' => $score,
            'status' => $final ? 'final' : 'open',
        );
        $parts = array();
        foreach ($set as $k => $v) {
            $parts[] = $k . ' = ' . ($v === null ? 'NULL' : "'" . str_replace(array('\\', "'"), array('\\\\', "''"), (string) $v) . "'");
        }
        $db->executeQuery("UPDATE ". $p ."_transfer_outcome SET ". implode(', ', $parts) ." WHERE id = ". $id);
        return (bool) $final;
    }

    // ------------------------------------------------------------------

    private static function insertRow(DbConnection $db, $table, $row) {
        $cols = array();
        $vals = array();
        foreach ($row as $k => $v) {
            $cols[] = $k;
            $vals[] = $v === null ? 'NULL' : "'" . str_replace(array('\\', "'"), array('\\\\', "''"), (string) $v) . "'";
        }
        $db->executeQuery("INSERT INTO ". $table ." (". implode(', ', $cols) .") VALUES (". implode(', ', $vals) .")");
    }

    private static function getWeights(WebSoccer $websoccer) {
        $w = array(40, 30, 30);
        try {
            $cfg = $websoccer->getConfig('transfer_outcome_weights');
            $parts = array_map('trim', explode(',', (string) $cfg));
            if (count($parts) === 3 && is_numeric($parts[0]) && is_numeric($parts[1]) && is_numeric($parts[2])) {
                $w = array(max(0, (float) $parts[0]), max(0, (float) $parts[1]), max(0, (float) $parts[2]));
            }
        } catch (Exception $e) {
        }
        return $w;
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

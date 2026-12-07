<?php
// CM23 | 2026-09-28 | Revision 1 | Transfer-Audit (User vs. CPU Nachvollziehbarkeit)
//
// Schreibt jede relevante Station einer Transfermarkt-Auktion in cm23_transfer_audit:
//   OFFER_PLACED      - jedes neue/aktualisierte Gebot (User, CPU-Hauptlogik, CPU-Formation)
//   AUCTION_RESOLVED  - Snapshot ALLER Gebote beim Zuschlag inkl. Score, Rang, Gewinner
//   OFFERS_DELETED    - Gebote, die ohne Transfer verschwinden (mit Grund)
//
// score = Wert, nach dem der Zuschlag entschieden wird (Abloese bzw. bei vereinslosen
// Spielern Handgeld + Vertragswert).
// Das Logging darf den Transferablauf nie stoeren: alle Fehler werden geschluckt.
// Abschaltbar ueber $conf["transfer_audit_enabled"] = "0";

class TransferAuditDataService {

    const SOURCE_USER = 'user';
    const SOURCE_CPU_MAIN = 'cpu_main';
    const SOURCE_CPU_FORMATION = 'cpu_formation';

    public static function isEnabled(WebSoccer $websoccer) {
        try {
            return $websoccer->getConfig('transfer_audit_enabled') !== '0';
        } catch (Exception $e) {
            return true;
        }
    }

    /**
     * Nach dem INSERT/UPDATE eines Gebots aufrufen.
     * Ohne $offerId wird das juengste Gebot von $clubId auf $playerId genommen.
     */
    public static function logOfferPlaced(WebSoccer $websoccer, DbConnection $db, $playerId, $clubId, $source, $offerId = 0) {
        if (!self::isEnabled($websoccer)) return;
        try {
            $offers = self::loadOffers($websoccer, $db, $playerId,
                $offerId > 0 ? 'A.id = ' . (int) $offerId
                             : 'A.verein_id = ' . (int) $clubId . ' ORDER BY A.id DESC LIMIT 1');
            foreach ($offers as $offer) {
                self::insert($websoccer, $db, 'OFFER_PLACED', null, $source, $offer);
            }
        } catch (Exception $e) {
            // never break the transfer flow
        }
    }

    /**
     * VOR executeOpenTransfers()->transferPlayer() aufrufen, solange alle Gebote noch existieren.
     */
    public static function logAuctionResolved(WebSoccer $websoccer, DbConnection $db, $playerId, $winnerBidId) {
        if (!self::isEnabled($websoccer)) return;
        try {
            // already sorted by the shared auction ranking
            $offers = self::loadOffers($websoccer, $db, $playerId, '1=1');
            if (!count($offers)) return;

            $winner = null;
            foreach ($offers as $o) {
                if ((int) $o['offer_id'] === (int) $winnerBidId) { $winner = $o; break; }
            }

            // Markiert den Fall, um den es geht: CPU gewinnt, obwohl ein User mehr Geld geboten hat.
            $flag = null;
            if ($winner && $winner['is_cpu']) {
                foreach ($offers as $o) {
                    if (!$o['is_cpu'] && $o['score'] > $winner['score']) {
                        $flag = 'user_higher_lost';
                        break;
                    }
                }
                if (!$flag && $winner['is_free_agent'] && $winner['amount'] > 0) {
                    $flag = 'cpu_phantom_fee_free_agent';
                }
            }

            $rank = 0;
            foreach ($offers as $o) {
                $rank++;
                $o['rank_no'] = $rank;
                $o['is_winner'] = ((int) $o['offer_id'] === (int) $winnerBidId) ? 1 : 0;
                self::insert($websoccer, $db, 'AUCTION_RESOLVED', $flag, 'job', $o);
            }
        } catch (Exception $e) {
        }
    }

    /**
     * VOR jedem DELETE von Geboten / Entfernen von der Transferliste aufrufen.
     * $reason z.B.: tl_expired, not_on_tl, formation_cleanup, no_bid_cpu_delist
     */
    public static function logOffersBeforeDelete(WebSoccer $websoccer, DbConnection $db, $playerId, $reason) {
        if (!self::isEnabled($websoccer)) return;
        try {
            $offers = self::loadOffers($websoccer, $db, $playerId, '1=1');
            foreach ($offers as $o) {
                self::insert($websoccer, $db, 'OFFERS_DELETED', $reason, 'job', $o);
            }
        } catch (Exception $e) {
        }
    }

    private static function loadOffers(WebSoccer $websoccer, DbConnection $db, $playerId, $condition) {
        $p = $websoccer->getConfig('db_prefix');
        $sql = "SELECT A.id AS offer_id, A.datum AS offer_date, A.verein_id AS bidder_club_id,
                       COALESCE(A.user_id, 0) AS bidder_user_id,
                       COALESCE(A.abloese, 0) AS amount, A.handgeld AS hand_money,
                       A.vertrag_spiele AS contract_matches, A.vertrag_gehalt AS contract_salary,
                       CASE WHEN (P.verein_id IS NULL OR P.verein_id = 0)
                            THEN A.handgeld + A.vertrag_spiele * A.vertrag_gehalt
                                 + IF(P.position IN ('Mittelfeld','Sturm'), 10 * A.vertrag_torpraemie, 0)
                            ELSE COALESCE(A.abloese, 0) END AS score,
                       P.id AS player_id, P.verein_id AS player_club_id, P.transfer_ende AS auction_end,
                       CAST(P.marktwert AS DECIMAL(15,0)) AS market_value
                FROM ". $p ."_transfer_angebot AS A
                INNER JOIN ". $p ."_spieler AS P ON P.id = A.spieler_id
                WHERE A.spieler_id = ". (int) $playerId ." AND ". $condition;
        if (strpos($condition, 'ORDER BY') === false) {
            $sql .= " ORDER BY " . TransfermarketDataService::getBidRankingOrderSql('A', 'P');
        }
        $result = $db->executeQuery($sql);
        $rows = array();
        while ($row = $result->fetch_assoc()) {
            $row['is_cpu'] = ((int) $row['bidder_user_id'] > 0) ? 0 : 1;
            $row['is_free_agent'] = ((int) $row['player_club_id'] > 0) ? 0 : 1;
            $row['is_late'] = ((int) $row['auction_end'] > 0 && (int) $row['offer_date'] > (int) $row['auction_end']) ? 1 : 0;
            foreach (array('amount', 'hand_money', 'score') as $k) $row[$k] = (int) $row[$k];
            $rows[] = $row;
        }
        $result->free();
        return $rows;
    }

    private static function insert(WebSoccer $websoccer, DbConnection $db, $event, $reason, $source, $o) {
        $columns = array(
            'created_at'       => $websoccer->getNowAsTimestamp(),
            'event'            => $event,
            'reason'           => (string) $reason,
            'source'           => $source,
            'player_id'        => (int) $o['player_id'],
            'player_club_id'   => (int) $o['player_club_id'],
            'is_free_agent'    => (int) $o['is_free_agent'],
            'auction_end'      => (int) $o['auction_end'],
            'market_value'     => (int) $o['market_value'],
            'offer_id'         => (int) $o['offer_id'],
            'offer_date'       => (int) $o['offer_date'],
            'is_late'          => (int) $o['is_late'],
            'bidder_club_id'   => (int) $o['bidder_club_id'],
            'bidder_user_id'   => (int) $o['bidder_user_id'],
            'is_cpu'           => (int) $o['is_cpu'],
            'amount'           => (int) $o['amount'],
            'hand_money'       => (int) $o['hand_money'],
            'contract_matches' => (int) $o['contract_matches'],
            'contract_salary'  => (int) $o['contract_salary'],
            'score'            => (int) $o['score'],
            'rank_no'          => isset($o['rank_no']) ? (int) $o['rank_no'] : '',
            'is_winner'        => isset($o['is_winner']) ? (int) $o['is_winner'] : 0,
        );
        // queryInsert schreibt '' als DEFAULT; 0-Werte muessen als String '0' rein.
        foreach ($columns as $k => $v) {
            if ($v === 0) $columns[$k] = '0';
        }
        $db->queryInsert($columns, $websoccer->getConfig('db_prefix') . '_transfer_audit');
    }
}

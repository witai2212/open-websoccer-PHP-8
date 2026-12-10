<?php
/******************************************************

  This file is part of OpenWebSoccer-Sim.
  CM23 Task 1007 | 25.08.2026 | Revision 1

******************************************************/

/**
 * Calculates sold tickets for a given match.
 *
 * @author Ingo Hofmann
 */
class SimulationAudienceCalculator {

    public static function computeAndSaveAudience(WebSoccer $websoccer, DbConnection $db, SimulationMatch $match) {
        // Task 1007: a managed neutral final stadium also activates 50/50 revenue sharing.
        $finalStadiumId = 0;
        if (class_exists('InternationalCupFinalDataService')) {
            $finalStadiumId = InternationalCupFinalDataService::getManagedFinalStadiumIdForMatch(
                $websoccer,
                $db,
                $match->id
            );
        }

        $homeInfo = self::getHomeInfo($websoccer, $db, $match->homeTeam->id, $finalStadiumId);
        if (!$homeInfo) {
            return;
        }

        // CM23 Task 1207: CPU-Vereine haben keinen User und damit keine Fanbeliebtheit (sonst 0).
        // Sobald die CPU-Wirtschaft laeuft (Schatten oder live), zaehlt stattdessen die Fanstimmung des Vereins.
        if (empty($homeInfo['team_user_id']) && class_exists('ComputerEconomyDataService')
                && ComputerEconomyDataService::getMode($websoccer) != 'off') {
            $homeInfo['popularity'] = (int) $homeInfo['team_fan_mood'];
        }

        $isAttractiveMatch = FALSE;
        if ($match->type == 'Pokalspiel') {
            $isAttractiveMatch = TRUE;
        } elseif ($match->type == 'Ligaspiel') {
            $tcolumns = 'sa_punkte';
            $fromTable = $websoccer->getConfig('db_prefix') . '_verein';
            $whereCondition = 'id = %d';

            $result = $db->querySelect($tcolumns, $fromTable, $whereCondition, $match->homeTeam->id);
            $home = $result->fetch_array();
            $result->free();

            $result = $db->querySelect($tcolumns, $fromTable, $whereCondition, $match->guestTeam->id);
            $guest = $result->fetch_array();
            $result->free();

            if (abs($home['sa_punkte'] - $guest['sa_punkte']) <= 9) {
                $isAttractiveMatch = TRUE;
            }
        }

        $maintenanceInfluence = $homeInfo['level_videowall'] * $websoccer->getConfig('stadium_videowall_effect');
        $maintenanceInfluenceSeats = (5 - $homeInfo['level_seatsquality']) * $websoccer->getConfig('stadium_seatsquality_effect');
        $maintenanceInfluenceVip = (5 - $homeInfo['level_vipquality']) * $websoccer->getConfig('stadium_vipquality_effect');

        $rateStands = self::computeRate(
            $homeInfo['avg_price_stands'],
            $homeInfo['avg_sales_stands'],
            $homeInfo['price_stands'],
            $homeInfo['popularity'],
            $isAttractiveMatch,
            $maintenanceInfluence
        );
        $rateSeats = self::computeRate(
            $homeInfo['avg_price_seats'],
            $homeInfo['avg_sales_seats'],
            $homeInfo['price_seats'],
            $homeInfo['popularity'],
            $isAttractiveMatch,
            $maintenanceInfluence - $maintenanceInfluenceSeats
        );
        $rateStandsGrand = self::computeRate(
            $homeInfo['avg_price_stands'] * 1.2,
            $homeInfo['avg_sales_stands_grand'],
            $homeInfo['price_stands_grand'],
            $homeInfo['popularity'],
            $isAttractiveMatch,
            $maintenanceInfluence
        );
        $rateSeatsGrand = self::computeRate(
            $homeInfo['avg_price_seats'] * 1.2,
            $homeInfo['avg_sales_seats_grand'],
            $homeInfo['price_seats_grand'],
            $homeInfo['popularity'],
            $isAttractiveMatch,
            $maintenanceInfluence - $maintenanceInfluenceSeats
        );
        $rateVip = self::computeRate(
            $homeInfo['avg_price_vip'],
            $homeInfo['avg_sales_vip'],
            $homeInfo['price_vip'],
            $homeInfo['popularity'],
            $isAttractiveMatch,
            $maintenanceInfluence - $maintenanceInfluenceVip
        );

        $event = new TicketsComputedEvent(
            $websoccer,
            $db,
            I18n::getInstance($websoccer->getConfig('supported_languages')),
            $match,
            $homeInfo['stadium_id'],
            $rateStands,
            $rateSeats,
            $rateStandsGrand,
            $rateSeatsGrand,
            $rateVip
        );
        PluginMediator::dispatchEvent($event);

        if ($rateStands == 1 && $rateSeats == 1 && $rateStandsGrand == 1 && $rateSeatsGrand == 1 && $rateVip == 1) {
            $match->isSoldOut = TRUE;
        }

        $tickets_stands = min(1, max(0, $rateStands)) * $homeInfo['places_stands'];
        $tickets_seats = min(1, max(0, $rateSeats)) * $homeInfo['places_seats'];
        $tickets_stands_grand = min(1, max(0, $rateStandsGrand)) * $homeInfo['places_stands_grand'];
        $tickets_seats_grand = min(1, max(0, $rateSeatsGrand)) * $homeInfo['places_seats_grand'];
        $tickets_vip = min(1, max(0, $rateVip)) * $homeInfo['places_vip'];

        StadiumAttendanceDataService::saveMatchAttendance(
            $websoccer,
            $db,
            $match,
            $homeInfo,
            $tickets_stands,
            $tickets_seats,
            $tickets_stands_grand,
            $tickets_seats_grand,
            $tickets_vip
        );

        $columns['last_steh'] = $tickets_stands;
        $columns['last_sitz'] = $tickets_seats;
        $columns['last_haupt_steh'] = $tickets_stands_grand;
        $columns['last_haupt_sitz'] = $tickets_seats_grand;
        $columns['last_vip'] = $tickets_vip;
        $fromTable = $websoccer->getConfig('db_prefix') . '_verein';
        $whereCondition = 'id = %d';
        $db->queryUpdate($columns, $fromTable, $whereCondition, $match->homeTeam->id);

        $mcolumns['zuschauer'] = $tickets_stands + $tickets_seats + $tickets_stands_grand
            + $tickets_seats_grand + $tickets_vip;
        $fromTable = $websoccer->getConfig('db_prefix') . '_spiel';
        $db->queryUpdate($mcolumns, $fromTable, $whereCondition, $match->id);

        $revenue = $tickets_stands * $homeInfo['price_stands'];
        $revenue += $tickets_seats * $homeInfo['price_seats'];
        $revenue += $tickets_stands_grand * $homeInfo['price_stands_grand'];
        $revenue += $tickets_seats_grand * $homeInfo['price_seats_grand'];
        $revenue += $tickets_vip * $homeInfo['price_vip'];
        $revenue = (int) round($revenue);

        // Task 1117b: Freundschaftsspiele teilen die Einnahmen (Standard 50/50).
        $guestSharePercent = 0;
        if ($finalStadiumId > 0) {
            $guestSharePercent = 50;
        } elseif ($match->type == 'Freundschaft' && class_exists('FriendlyMatchDataService')) {
            $guestSharePercent = FriendlyMatchDataService::getGuestIncomeSharePercent($websoccer);
        }

        if ($guestSharePercent > 0) {
            $guestRevenue = (int) floor($revenue * $guestSharePercent / 100);
            $homeRevenue = $revenue - $guestRevenue;

            // CM23 Task 1214: geteilte Einnahmen eines Freundschaftsspiels im Kontoauszug kenntlich machen.
            // Der Text nennt 50 %, daher nur bei genau dieser Aufteilung.
            $ticketSubject = ($match->type == 'Freundschaft' && $guestSharePercent == 50)
                ? 'match_ticketrevenue_friendly_subject' : 'match_ticketrevenue_subject';

            BankAccountDataService::creditAmount(
                $websoccer,
                $db,
                $match->homeTeam->id,
                $homeRevenue,
                $ticketSubject,
                'match_ticketrevenue_sender'
            );
            BankAccountDataService::creditAmount(
                $websoccer,
                $db,
                $match->guestTeam->id,
                $guestRevenue,
                $ticketSubject,
                'match_ticketrevenue_sender'
            );
        } else {
            BankAccountDataService::creditAmount(
                $websoccer,
                $db,
                $match->homeTeam->id,
                $revenue,
                'match_ticketrevenue_subject',
                'match_ticketrevenue_sender'
            );
        }

        self::weakenPlayersDueToGrassQuality($websoccer, $homeInfo, $match);
        self::updateMaintenanceStatus($websoccer, $db, $homeInfo);
    }

    private static function getHomeInfo($websoccer, $db, $teamId, $customStadiumId = 0) {
        $fromTable = $websoccer->getConfig('db_prefix') . '_verein AS T';
        if ((int) $customStadiumId > 0) {
            $fromTable .= ' INNER JOIN ' . $websoccer->getConfig('db_prefix') . '_stadion AS S ON S.id = ' . (int) $customStadiumId;
        } else {
            $fromTable .= ' INNER JOIN ' . $websoccer->getConfig('db_prefix') . '_stadion AS S ON S.id = T.stadion_id';
        }
        $fromTable .= ' INNER JOIN ' . $websoccer->getConfig('db_prefix') . '_liga AS L ON L.id = T.liga_id';
        $fromTable .= ' LEFT JOIN ' . $websoccer->getConfig('db_prefix') . '_user AS U ON U.id = T.user_id';
        $whereCondition = 'T.id = %d';

        $columns['S.id'] = 'stadium_id';
        $columns['S.p_steh'] = 'places_stands';
        $columns['S.p_sitz'] = 'places_seats';
        $columns['S.p_haupt_steh'] = 'places_stands_grand';
        $columns['S.p_haupt_sitz'] = 'places_seats_grand';
        $columns['S.p_vip'] = 'places_vip';

        $columns['S.level_pitch'] = 'level_pitch';
        $columns['S.level_videowall'] = 'level_videowall';
        $columns['S.level_seatsquality'] = 'level_seatsquality';
        $columns['S.level_vipquality'] = 'level_vipquality';

        $columns['S.maintenance_pitch'] = 'maintenance_pitch';
        $columns['S.maintenance_videowall'] = 'maintenance_videowall';
        $columns['S.maintenance_seatsquality'] = 'maintenance_seatsquality';
        $columns['S.maintenance_vipquality'] = 'maintenance_vipquality';

        $columns['U.fanbeliebtheit'] = 'popularity';
        $columns['T.user_id'] = 'team_user_id'; // CM23 Task 1205: CPU-Mindeststufe Stadion
        $columns['T.fan_mood'] = 'team_fan_mood'; // CM23 Task 1207: Zuschauerquote der CPU

        $columns['T.preis_stehen'] = 'price_stands';
        $columns['T.preis_sitz'] = 'price_seats';
        $columns['T.preis_haupt_stehen'] = 'price_stands_grand';
        $columns['T.preis_haupt_sitze'] = 'price_seats_grand';
        $columns['T.preis_vip'] = 'price_vip';

        $columns['L.p_steh'] = 'avg_sales_stands';
        $columns['L.p_sitz'] = 'avg_sales_seats';
        $columns['L.p_haupt_steh'] = 'avg_sales_stands_grand';
        $columns['L.p_haupt_sitz'] = 'avg_sales_seats_grand';
        $columns['L.p_vip'] = 'avg_sales_vip';

        $columns['L.preis_steh'] = 'avg_price_stands';
        $columns['L.preis_sitz'] = 'avg_price_seats';
        $columns['L.preis_vip'] = 'avg_price_vip';

        $result = $db->querySelect($columns, $fromTable, $whereCondition, $teamId);
        $record = $result->fetch_array();
        $result->free();
        return $record;
    }

    private static function computeRate($avgPrice, $avgSales, $actualPrice, $fanpopularity, $isAttractiveMatch, $maintenanceInfluence) {
        $rate = 100 - pow((10 / (2.5 * $avgPrice) * $actualPrice), 2);
        $deviation = $avgSales - (100 - pow((10 / (2.5 * $avgPrice) * $avgPrice), 2));
        $rate = $rate + $deviation;
        if ($rate > 0) {
            $rate = $rate - 10 + 1/5 * $fanpopularity;
        }
        if ($isAttractiveMatch) {
            $rate = $rate * 1.1;
        }
        if ($rate > 0) {
            $rate = $rate + $maintenanceInfluence;
        }
        return min(100, max(0, $rate)) / 100;
    }

    private static function updateMaintenanceStatus(WebSoccer $websoccer, DbConnection $db, $homeInfo) {
        $columns = array(
            'maintenance_pitch' => $homeInfo['maintenance_pitch'] - 1,
            'maintenance_videowall' => $homeInfo['maintenance_videowall'] - 1,
            'maintenance_seatsquality' => $homeInfo['maintenance_seatsquality'] - 1,
            'maintenance_vipquality' => $homeInfo['maintenance_vipquality'] - 1
        );

        $types = array('pitch', 'videowall', 'seatsquality', 'vipquality');
        foreach ($types as $type) {
            if ($columns['maintenance_' . $type] <= 0) {
                $columns['maintenance_' . $type] = $websoccer->getConfig('stadium_maintenanceinterval_' . $type);
                $columns['level_' . $type] = max(0, $homeInfo['level_' . $type] - 1);
            }
        }

        // CM23 Task 1205: CPU-Vereine reparieren (noch) nicht selbst. Bis die CPU-Wirtschaft
        // ihren Rasen bezahlt (Phase 3), faellt der Rasen bei CPU-Vereinen nicht unter
        // cpu_stadium_min_pitch_level (Standard 3). Sonst verlieren ihre Spieler daheim bis zu 5 Punkte Technik.
        // CM23 Task 1208: im Modus live repariert die CPU selbst (ComputerEconomyManagerService), dann keine Untergrenze mehr.
        $economyLive = class_exists('ComputerEconomyDataService') && ComputerEconomyDataService::getMode($websoccer) == 'live';
        if (!$economyLive && empty($homeInfo['team_user_id']) && isset($columns['level_pitch'])) {
            $minPitch = self::getCpuMinPitchLevel($websoccer);
            if ($minPitch > 0 && (int) $homeInfo['level_pitch'] >= $minPitch) {
                $columns['level_pitch'] = max($minPitch, (int) $columns['level_pitch']);
            }
        }

        $db->queryUpdate(
            $columns,
            $websoccer->getConfig('db_prefix') . '_stadion',
            'id = %d',
            $homeInfo['stadium_id']
        );
    }

    private static function getCpuMinPitchLevel(WebSoccer $websoccer) {
        global $conf;
        if (isset($conf['cpu_stadium_min_pitch_level']) && strlen($conf['cpu_stadium_min_pitch_level'])) {
            return max(0, min(5, (int) $conf['cpu_stadium_min_pitch_level']));
        }
        return 3;
    }

    private static function weakenPlayersDueToGrassQuality(WebSoccer $websoccer, $homeInfo, SimulationMatch $match) {
        $strengthChange = (5 - $homeInfo['level_pitch']) * $websoccer->getConfig('stadium_pitch_effect');
        if ($strengthChange && $match->type != 'Freundschaft') {
            $playersAndPositions = $match->homeTeam->positionsAndPlayers;
            foreach ($playersAndPositions as $positions => $players) {
                foreach ($players as $player) {
                    $player->strengthTech = max(1, $player->strengthTech - $strengthChange);
                }
            }
        }
    }
}
?>

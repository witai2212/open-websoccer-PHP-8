<?php
// CM23 | 2026-09-06 | Revision 1 | Task 1011 follow-up
// CM23 | 2026-10-11 | Revision 2 | Task 1102: cron only (security token), run lock instead of session gating
// CM23 | 2026-12-07 | Revision 3 | Datei-Log: generated/logs/reload_content_JJJJ-MM-TT.log (CronLogService)
//
// Cron URL: .../webservices/reload_content.php?sectoken=<webjobexecution_key>&session=1

define('BASE_FOLDER', __DIR__ .'/..');
include(BASE_FOLDER . '/admin/config/global.inc.php');
include(BASE_FOLDER . '/generated/config.inc.php');

// CM23 Revision 3: gesamte Ausgabe + Fehler mit Stacktrace + Abbrueche in eine Logdatei (Token wird maskiert).
CronLogService::start('reload_content', $website);
CronLogService::captureOutput();

if (!defined('JOBS_CONFIG_FILE')) {
    define('JOBS_CONFIG_FILE', BASE_FOLDER . '/admin/config/jobs.xml');
}

if($conf["offline"]=="online" && $conf["auto_simulation"]=="on") {

    // CM23 Task 1102: only the external cron job may run this script (same key as executeJob.php)
    $expectedToken = isset($conf["webjobexecution_key"]) ? (string) $conf["webjobexecution_key"] : '';
    $givenToken = isset($_GET['sectoken']) ? (string) $_GET['sectoken'] : '';
    if ($expectedToken === '' || !hash_equals($expectedToken, $givenToken)) {
        echo "Invalid or missing security token\n";
        exit;
    }

    $sec = 5000;
    // CM23 Task 1102: numeric session id only (was written unescaped into SQL), default 1
    $session_id = (isset($_GET['session']) && ctype_digit((string) $_GET['session']) && (int) $_GET['session'] > 0)
        ? (int) $_GET['session']
        : 1;

    // CM23 Task 1102: one run at a time. MySQL releases the lock automatically when the
    // request ends or dies, so it can never stay stuck (unlike the old session marker).
    $reloadLockName = $db->connection->real_escape_string($website->getConfig('db_prefix') . '_reload_content');
    $reloadLockResult = $db->executeQuery("SELECT GET_LOCK('" . $reloadLockName . "', 0) AS acquired");
    $reloadLockRow = $reloadLockResult->fetch_assoc();
    $reloadLockResult->free();
    if (!$reloadLockRow || (int) $reloadLockRow['acquired'] !== 1) {
        echo date('H:i:s') . " Another reload run is still active - skipped.\n";
        exit;
    }

    // CM23 Task 1210: Ein Lauf darf nicht mittendrin enden, nur weil der Aufrufer (Docker, Read-Timeout 120 s)
    // die Verbindung schliesst. Sonst bricht z. B. ein Spielende nach den Buchungen, aber vor berechnet = 1 ab.
    // Der Lock oben verhindert, dass der naechste Aufruf parallel startet.
    ignore_user_abort(true);
    if (function_exists('set_time_limit')) {
        @set_time_limit(300);
    }
    
    /**
     * Get cm23_config record.
     */
    function getConfig($website, $db, $name) {
        
        $query = "SELECT * FROM ". $website->getConfig('db_prefix') ."_config WHERE name='".$name."'";
        $result = $db->executeQuery($query);
        $config = $result->fetch_assoc();
        $result->free();
        
        return $config;
    }
    
    /**
     * Update cm23_config timestamp.
     */
    function updateConfigTimestamp($website, $db, $name, $now, $descr) {
        $query = "UPDATE ". $website->getConfig('db_prefix') ."_config SET zeitstempel='".$now."', descr='".$descr."' WHERE name='".$name."'";
        $db->executeQuery($query);
    }
    
    /**
     * Safe result helper.
     */
    function getTrainingResultValue($result, $key) {
        return isset($result[$key]) ? (int) $result[$key] : 0;
    }
    
    /**
     * Execute one optional maintenance operation without breaking the whole reload script.
     */
    function executeSafeOperation($label, $callback) {
        echo $label . "\n";
    
        try {
            $callback();
        } catch (Throwable $e) {
            echo "[" . $label . "] skipped: " . $e->getMessage() . "\n";
            CronLogService::exception('reload_content', $label . ' fehlgeschlagen: ' . $e->getMessage(), $e);
        }
    }
    
    /**
     * Execute an existing job class once from this combined reload script.
     * The last argument disables the AbstractJob single-run lock because this wrapper already owns the reload session lock.
     */
    function executeConfiguredJobOnce($website, $db, $i18n, $jobId, $jobClass) {
        if (!class_exists($jobClass)) {
            echo "[" . $jobClass . "] skipped: class not found.\n";
            return;
        }
    
        $job = new $jobClass($website, $db, $i18n, $jobId, false);
        $job->execute();
        unset($job);
    }
    
    function isWeekend(): bool {
        $date = new DateTimeImmutable(
            'now',
            new DateTimeZone('Europe/Berlin')
        );
    
        return (int) $date->format('N') >= 6;
    }
    
    // Get configurations
    $zeitstempel = getConfig($website, $db, 'marketvalue');
    $mw_zeitstempel = $zeitstempel['zeitstempel'];
    
    $now = $website->getNowAsTimestamp();
    $openMatches = MatchesDataService::countOpenMatches($website, $db);
    $openYouthMatches = YouthMatchesDataService::getOpenYouthMatches($website, $db);
    
    // Get match simulation session info
    $active_session = getConfig($website, $db, 'match_simulation');
    $active_session_bool = $active_session['zeitstempel'];
    $active_session_id = $active_session['descr'];
    
    echo date('H:i:s') . "\n";
    echo "Session: $session_id | Active Session: $active_session_id | M's: $openMatches\n";
    
    // CM23 Task 1102: no more blocking by another session id - the run lock above prevents parallel runs.
    // A marker of another session only means that run was aborted; it is simply taken over.
    if ($active_session_id >= 1 && $active_session_id != $session_id) {
        echo "note: run of session " . (int) $active_session_id . " did not finish - taking over\n";
    }

    {
        
        // compute matches
        if ($openMatches > 0) {
            
            echo "Executing m simulation...\n";
            updateConfigTimestamp($website, $db, 'match_simulation', '1', $session_id);
            MatchSimulationExecutor::simulateOpenMatches($website, $db);
            
        // compute youth matches
        } elseif ($openYouthMatches > 0) {
            
            echo "Executing ym simulation...\n";
            updateConfigTimestamp($website, $db, 'match_simulation', '1', $session_id);
            YouthMatchSimulationExecutor::simulateOpenYouthMatches($website, $db, 5);
            
        // compute other stuff: transfers, automatic training, market values, daily jobs
        } else {
            
            echo "Executing other operations...\n";
            
            $i18n = I18n::getInstance($website->getConfig('supported_languages'));
            $i18n->setCurrentLanguage('de');
            
            include_once(sprintf(CONFIGCACHE_MESSAGES, $i18n->getCurrentLanguage()));
            include_once(sprintf(CONFIGCACHE_ENTITYMESSAGES, $i18n->getCurrentLanguage()));
            
            executeSafeOperation('[ComputerBudgetProtectionDataService] Ensuring CPU budgets...', function() use ($website, $db) {
                $budgetResult = ComputerBudgetProtectionDataService::subsidizeAllComputerClubs($website, $db);
                echo "[CPU budget] clubs: " . (int) $budgetResult['clubs'] . ", amount: " . (int) $budgetResult['amount'] . "\n";
            });
            executeSafeOperation('[NewsDataService] Trimming news archive...', function() use ($website, $db) {
                echo "[News] deleted: " . (int) NewsDataService::trimToMaximum($website, $db) . "\n";
            });
    
            // Date-based jobs first: completed camps are removed before automatic training checks active camps.
            executeSafeOperation('[AcceptStadiumConstructionWorkJob] Executing stadium const. and training camp...', function() use ($website, $db, $i18n) {
                executeConfiguredJobOnce($website, $db, $i18n, 'stadium', 'AcceptStadiumConstructionWorkJob');
            });
            
            // Transfer jobs are independent from matchday processing, but should only run once no match simulation is active.
            executeSafeOperation('[TransfermarketDataService] Executing open transfers...', function() use ($website, $db) {
                TransfermarketDataService::executeOpenTransfers($website, $db);
            });
            
            // CM23 Task 1117b: Freundschaftsspiele (abgelaufene Gesuche, Kollisionen, CPU-Annahme/-Gesuche)
            executeSafeOperation('[FriendlyMatchDataService] Processing friendly matches...', function() use ($website, $db) {
                if (class_exists('FriendlyMatchDataService')) {
                    $friendly = FriendlyMatchDataService::processScheduled($website, $db);
                    echo "[Friendly] cancelled: " . (int) $friendly['cancelled'] . ", cpu accepted: " . (int) $friendly['cpu_accepted']
                        . ", cpu created: " . (int) $friendly['cpu_created'] . "\n";
                }
            });

            // CM23 Task 1117: Vorvertragsangebote entscheiden (Bedenkzeit = Spiele des aktuellen Vereins,
            // spaetestens bevor der Vertrag auslaeuft). War bisher nur im inaktiven ExecuteTransfersJob.
            executeSafeOperation('[PlayerPrecontractDataService] Processing pre-contract decisions...', function() use ($website, $db) {
                echo "[Precontract] decided players: " . (int) PlayerPrecontractDataService::processOpenOffers($website, $db) . "\n";
            });

            // CM23 Task 1202: angenommene Vorvertraege vollziehen, sobald der Vertrag beim alten Verein
            // abgelaufen ist (vertrag_spiele = 0). Vorher nur beim Saisonwechsel -> Spieler blieben mit 0 Spielen haengen.
            executeSafeOperation('[PlayerPrecontractDataService] Executing pre-contract transfers (expired contracts)...', function() use ($website, $db) {
                echo "[Precontract] transfers executed: " . (int) PlayerPrecontractDataService::executeAcceptedTransfers($website, $db, true) . "\n";
            });
            
            // CM23 Task 1209: Formations-Logik wieder aktiv (lief seit Task 1102 nicht mehr, nur noch im alten ComputerTransfersJob).
            // Reihenfolge wie im Job: Formationsbedarf -> Basis-Logik -> Stammspieler der Formation von der Liste nehmen.
            executeSafeOperation('[ComputerFormationTransferStrategyDataService] Formation-driven CPU transfers...', function() use ($website, $db) {
                ComputerFormationTransferStrategyDataService::prepareFormationDrivenTransfers($website, $db);
            });
            executeSafeOperation('[ComputerTransfersDataService] Executing computer transfers and loans...', function() use ($website, $db) {
                ComputerTransfersDataService::executeComputerBids($website, $db, false);
            });
            executeSafeOperation('[ComputerFormationTransferStrategyDataService] Protecting formation starters...', function() use ($website, $db) {
                ComputerFormationTransferStrategyDataService::cleanupFormationDrivenTransfers($website, $db);
            });

            // CM23 2026-10-12: Transfer-Ergebnis (Einsatz, Note, Marktwert vs. Preis). Begrenzt sich selbst:
            // je Lauf max. transfer_outcome_batch Transfers, offene werden hoechstens einmal pro Tag neu bewertet.
            executeSafeOperation('[TransferOutcomeDataService] Evaluating transfer outcomes...', function() use ($website, $db) {
                if (class_exists('TransferOutcomeDataService')) {
                    $outcome = TransferOutcomeDataService::process($website, $db);
                    echo "[TransferOutcome] created: " . (int) $outcome['created'] . ", evaluated: " . (int) $outcome['evaluated']
                        . ", finalized: " . (int) $outcome['finalized'] . "\n";
                }
            });
            
            // Loan reports/development are processed during match simulation,
            // when borrowed players appear in DataUpdateSimulatorObserver.
            
            // CM23 Task 1212: ScoutingMatchdayJob und ClubStaffMatchdayJob laufen hier nicht mehr. Scouting und Mitarbeitergehaelter
            // bucht bereits das MatchCompletedEvent je Spiel und Verein (ScoutingPlugin, ClubStaffPlugin). Die Jobs buchten zusaetzlich
            // fuer alle Vereine, also doppelt und auch ohne eigenes Spiel.
            
            // Automatic normal training after completed matchday.
            // This must NOT be inside the once-a-day block.
            // The training plan's last_match_id prevents duplicate execution for the same match.
            executeSafeOperation('[TrainingDataService] Executing automatic training...', function() use ($website, $db, $i18n) {
                $trainingResult = TrainingDataService::processAutomaticTrainingMatchday($website, $db, $i18n);
                
                echo "[TrainingMatchdayJob] processed: " . getTrainingResultValue($trainingResult, 'processed') . "\n";
                echo "[TrainingMatchdayJob] skipped because interval is active: " . getTrainingResultValue($trainingResult, 'skipped_interval') . "\n";
                echo "[TrainingMatchdayJob] skipped without units: " . getTrainingResultValue($trainingResult, 'skipped_no_units') . "\n";
                echo "[TrainingMatchdayJob] skipped in training camp: " . getTrainingResultValue($trainingResult, 'skipped_camp') . "\n";
            });
            
            // CM23 Task 1216: offene Direktangebote loeschen, deren Spieler nicht mehr beim Empfaengerverein ist
            executeSafeOperation('[DirectTransfersDataService] Deleting orphaned direct offers...', function() use ($website, $db) {
                echo "[DirectOffers] deleted: " . (int) DirectTransfersDataService::deleteOrphanedOffers($website, $db) . "\n";
            });
            
            executeSafeOperation('[ClubPartnershipDataService] Creating CPU partnership offers...', function() use ($website, $db, $i18n) {
                $partnershipOfferResult = ClubPartnershipDataService::processComputerDirectOffers($website, $db, $i18n);
                echo "[ClubPartnershipOffers] checked: " . (int) $partnershipOfferResult['checked'] . ", created: " . (int) $partnershipOfferResult['created'] . "\n";
            });
    
            executeSafeOperation('[ManagerCareerDataService] Executing manager career job offers...', function() use ($website, $db, $i18n) {
                $careerResult = ManagerCareerDataService::processJobOffersMatchday($website, $db, $i18n);
                echo "[ManagerCareerJob] users processed: " . getTrainingResultValue($careerResult, 'processed') . "\n";
                echo "[ManagerCareerJob] offers created: " . getTrainingResultValue($careerResult, 'created') . "\n";
                echo "[ManagerCareerJob] applications processed: " . getTrainingResultValue($careerResult, 'applications_processed') . "\n";
                echo "[ManagerCareerJob] applications accepted: " . getTrainingResultValue($careerResult, 'applications_accepted') . "\n";
                echo "[ManagerCareerJob] applications rejected: " . getTrainingResultValue($careerResult, 'applications_rejected') . "\n";
                echo "[ManagerCareerJob] sack checks: " . getTrainingResultValue($careerResult, 'sack_checks') . "\n";
                echo "[ManagerCareerJob] sacked managers: " . getTrainingResultValue($careerResult, 'sacked') . "\n";
                echo "[ManagerCareerJob] awards created: " . getTrainingResultValue($careerResult, 'awards_created') . "\n";
            });
            
            executeSafeOperation('[UpdateStatisticsJob] Updating league statistics...', function() use ($website, $db, $i18n) {
                executeConfiguredJobOnce($website, $db, $i18n, 'stats', 'UpdateStatisticsJob');
            });
            
            // CM23 Task 1215: Marktwerte taeglich anpassen, je Lauf ein Paket (erst Profis, dann Jugend)
            executeSafeOperation('[PlayerMarketValueDataService] Adjusting market values...', function() use ($website, $db) {
                $mv = PlayerMarketValueDataService::processDailyAdjustment($website, $db);
                echo "[MarketValue] " . ($mv['scope'] === '' ? 'finished for today' : $mv['scope'] . ", processed: " . (int) $mv['processed']
                    . ", changed: " . (int) $mv['changed'] . ", old: " . $mv['old_total'] . ", new: " . $mv['new_total']
                    . ($mv['done'] ? ', scope done' : '')) . "\n";
            });
            
            // once a day
            if (($mw_zeitstempel + 86400) < $now) {
                
                if(!isWeekend()) {
                    executeSafeOperation('[StockMarketDataService] Executing stock market update...', function() use ($website, $db) {
                        StockMarketDataService::updateStockDataFromAlphavantage($website, $db);
                    });
                }
                
                executeSafeOperation('[TransfermarketDataService] Moving players without team to transfer market...', function() use ($website, $db) {
                    TransfermarketDataService::movePlayersWithoutTeamToTransfermarket($website, $db);
                });
                executeSafeOperation('[ComputerYouthTeamsDataService] Executing computer youth teams...', function() use ($website, $db, $i18n) {
                    ComputerYouthTeamsDataService::execute($website, $db, $i18n);
                });
                executeSafeOperation('[UserInactivityCheckJob] Updating user inactivity...', function() use ($website, $db, $i18n) {
                    executeConfiguredJobOnce($website, $db, $i18n, 'usractv', 'UserInactivityCheckJob');
                });

                // CM23 Task 1208: CPU-Wirtschaft (Budgets, Sponsor, Namensrechte, Ticketpreise, Stadion), nur Modus live
                executeSafeOperation('[ComputerEconomyManagerService] CPU economy daily run...', function() use ($website, $db) {
                    if (class_exists('ComputerEconomyManagerService')) {
                        $economy = ComputerEconomyManagerService::runDaily($website, $db);
                        echo "[CPU economy] budgets: " . (int) $economy['budgets'] . ", sponsors: " . (int) $economy['sponsors']
                            . ", naming: " . (int) $economy['naming'] . ", tickets: " . (int) $economy['tickets']
                            . ", repairs: " . (int) $economy['repairs'] . " (" . (int) $economy['repair_amount'] . ")"
                            . ", staff: " . (int) $economy['staff'] . ", scouting: " . (int) $economy['scouting'] . "\n"; // CM23 Task 1211
                    }
                });
                
                updateConfigTimestamp($website, $db, 'marketvalue', $now, '0');
                
            }
            
            executeSafeOperation('[ComputerBudgetProtectionDataService] Final CPU budget protection...', function() use ($website, $db) {
                ComputerBudgetProtectionDataService::subsidizeAllComputerClubs($website, $db);
            });
    
            updateConfigTimestamp($website, $db, 'match_simulation', '0', '0');
        }
    }
    
} else {
    echo"Service is set offline.\n";
}
echo "__________________________________\n";
?>

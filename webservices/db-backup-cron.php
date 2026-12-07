<?php
/******************************************************

  CM23 Task 1118 | Automatisches Datenbank-Backup.

  Regelmaessig aufrufen (z. B. alle 5 Minuten):
    https://<domain>/webservices/db-backup-cron.php?key=<db_backup_cron_key>

  Jeder Aufruf arbeitet max. ~25 Sekunden. Ist kein Backup faellig
  (db_backup_interval_hours, Standard 24), passiert nichts.
  Ohne gesetzten Schluessel ist der Endpunkt deaktiviert.

******************************************************/

define('BASE_FOLDER', __DIR__ . '/..');
include(BASE_FOLDER . '/admin/config/global.inc.php');

header('Content-Type: application/json; charset=utf-8');

// CM23 2026-12-07: Datei-Log generated/logs/db_backup_cron_JJJJ-MM-TT.log
CronLogService::start('db_backup_cron', $website, 'DEBUG'); // Start/Ende nur bei DEBUG (Aufruf alle 5 Min.)

try {
    $expected = (string) $website->getConfig('db_backup_cron_key');
} catch (Exception $e) {
    $expected = '';
}
$given = isset($_GET['key']) ? (string) $_GET['key'] : '';

if (strlen($expected) < 16 || !hash_equals($expected, $given)) {
    CronLogService::warning('db_backup_cron', 'Aufruf ohne gueltigen Schluessel abgewiesen');
    header('HTTP/1.1 403 Forbidden');
    echo json_encode(array('status' => 'forbidden'));
    exit;
}

try {
    $cronResult = DatabaseBackupService::runCron($website, $db, 25);
    $cronStatus = (is_array($cronResult) && isset($cronResult['status'])) ? (string) $cronResult['status'] : '';
    // "idle" (kein Backup faellig) nur bei DEBUG loggen, sonst alle 5 Minuten eine Zeile.
    CronLogService::log($cronStatus === 'idle' ? 'DEBUG' : ($cronStatus === 'error' ? 'ERROR' : 'INFO'),
        'DatabaseBackupService', 'Ergebnis: ' . json_encode($cronResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    echo json_encode($cronResult);
} catch (Exception $e) {
    CronLogService::exception('DatabaseBackupService', 'Backup fehlgeschlagen: ' . $e->getMessage(), $e);
    echo json_encode(array('status' => 'error', 'error' => $e->getMessage()));
}
?>

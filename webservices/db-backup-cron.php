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

try {
    $expected = (string) $website->getConfig('db_backup_cron_key');
} catch (Exception $e) {
    $expected = '';
}
$given = isset($_GET['key']) ? (string) $_GET['key'] : '';

if (strlen($expected) < 16 || !hash_equals($expected, $given)) {
    header('HTTP/1.1 403 Forbidden');
    echo json_encode(array('status' => 'forbidden'));
    exit;
}

try {
    echo json_encode(DatabaseBackupService::runCron($website, $db, 25));
} catch (Exception $e) {
    echo json_encode(array('status' => 'error', 'error' => $e->getMessage()));
}
?>

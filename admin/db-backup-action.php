<?php
/******************************************************

  CM23 Task 1118 | Datenbank-Backup: Schritt-Endpunkt (JSON) und Download.
  Nur fuer angemeldete Administratoren.

******************************************************/

define('BASE_FOLDER', __DIR__ . '/..');
include(BASE_FOLDER . '/admin/adminglobal.inc.php');

if (empty($admin['r_admin'])) {
    header('HTTP/1.1 403 Forbidden');
    echo 'Access denied';
    exit;
}

$do = isset($_REQUEST['do']) ? $_REQUEST['do'] : '';
$backupId = isset($_REQUEST['backup']) ? (string) $_REQUEST['backup'] : '';

try {
    if ($do === 'step') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(DatabaseBackupService::step($website, $db, $backupId, 20));
        exit;
    }

    if ($do === 'download') {
        $path = DatabaseBackupService::getFilePath($backupId, isset($_GET['file']) ? (string) $_GET['file'] : '');
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="cm23_' . $backupId . '_' . basename($path) . '"');
        readfile($path);
        exit;
    }

    if ($do === 'zip') {
        if (!class_exists('ZipArchive')) {
            throw new Exception('ZipArchive ist auf diesem Server nicht verfuegbar. Bitte Dateien einzeln laden.');
        }
        $files = DatabaseBackupService::getFiles($backupId);
        $tmp = tempnam(sys_get_temp_dir(), 'cm23bk');
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== TRUE) {
            throw new Exception('ZIP kann nicht erstellt werden');
        }
        foreach ($files as $file) {
            $zip->addFile(DatabaseBackupService::getFilePath($backupId, $file['name']), $file['name']);
            if (method_exists($zip, 'setCompressionName')) {
                $zip->setCompressionName($file['name'], ZipArchive::CM_STORE); // bereits gzip-komprimiert
            }
        }
        $zip->close();
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: application/zip');
        header('Content-Length: ' . filesize($tmp));
        header('Content-Disposition: attachment; filename="cm23_backup_' . $backupId . '.zip"');
        readfile($tmp);
        @unlink($tmp);
        exit;
    }

    throw new Exception('Unbekannte Aktion');
} catch (Exception $e) {
    if ($do === 'step') {
        echo json_encode(array('status' => 'error', 'error' => $e->getMessage()));
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Fehler: ' . $e->getMessage();
    }
}
?>

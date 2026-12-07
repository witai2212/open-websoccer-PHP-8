<?php
/******************************************************

  CM23 Task 1118 | Datenbank-Backup (Admin-Center)

******************************************************/

$mainTitle = 'Datenbank-Backup';

if (empty($admin['r_admin'])) {
    throw new Exception($i18n->getMessage('error_access_denied'));
}

function dbBackupSize($bytes) {
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2, ',', '.') . ' GB';
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
    return number_format($bytes / 1024, 0, ',', '.') . ' KB';
}

$message = '';
$runBackupId = '';

try {
    if ($action === 'start') {
        $skip = !empty($_POST['skip_backup_tables']);
        $runBackupId = DatabaseBackupService::startBackup($website, $db, $skip, 'admin');
        $message = '<div class="alert alert-info">Backup ' . escapeOutput($runBackupId) . ' gestartet. Bitte diese Seite offen lassen, bis es fertig ist.</div>';
    } elseif ($action === 'resume' && isset($_GET['backup']) && DatabaseBackupService::isValidBackupId($_GET['backup'])) {
        $runBackupId = $_GET['backup'];
    } elseif ($action === 'delete' && isset($_GET['backup']) && DatabaseBackupService::isValidBackupId($_GET['backup'])) {
        DatabaseBackupService::deleteBackup($_GET['backup']);
        $message = '<div class="alert alert-success">Backup ' . escapeOutput($_GET['backup']) . ' geloescht.</div>';
    }
} catch (Exception $e) {
    $message = '<div class="alert alert-error">' . escapeOutput($e->getMessage()) . '</div>';
}

echo '<h1>' . escapeOutput($mainTitle) . '</h1>';
echo $message;
?>
<p>Exportiert die komplette Datenbank schrittweise (je Aufruf ca. 20 Sekunden) als komprimierte SQL-Dateien – eine oder mehrere Dateien je Tabelle (max. ca. 20 MB SQL je Datei), zusätzlich Views, Trigger und eine <code>manifest.json</code>.
Ablage: <code>generated/backups/</code> (per .htaccess gesperrt). Die Dateien lassen sich einzeln in phpMyAdmin importieren (Reihenfolge der Nummern, Trigger zuletzt).</p>

<form method="post" action="?site=db-backup" class="form-inline well well-small">
    <input type="hidden" name="action" value="start"/>
    <label class="checkbox"><input type="checkbox" name="skip_backup_tables" value="1" checked> Alte Sicherungstabellen (Name enthält „backup“) auslassen</label>
    &nbsp; <button type="submit" class="btn btn-primary"<?php echo $runBackupId ? ' disabled' : ''; ?>><i class="icon-download-alt icon-white"></i> Neues Backup starten</button>
</form>

<?php if ($runBackupId): ?>
<div id="backup-progress" class="well">
    <strong>Backup <?php echo escapeOutput($runBackupId); ?></strong>
    <div class="progress progress-striped active" style="margin: 10px 0;"><div class="bar" id="backup-bar" style="width: 0%;"></div></div>
    <div id="backup-text">Starte …</div>
</div>
<script>
(function() {
    var backupId = <?php echo json_encode($runBackupId); ?>;
    var errors = 0;
    function step() {
        var xhr = new XMLHttpRequest();
        xhr.open('POST', 'db-backup-action.php', true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        xhr.onload = function() {
            var s;
            try { s = JSON.parse(xhr.responseText); } catch (e) { return retry('Antwort nicht lesbar'); }
            errors = 0;
            document.getElementById('backup-bar').style.width = s.percent + '%';
            if (s.status === 'running') {
                document.getElementById('backup-text').innerHTML = 'Tabelle ' + s.tables_done + ' / ' + s.tables_total
                    + (s.current_table ? ' – ' + s.current_table + ' (' + s.current_rows.toLocaleString('de-DE') + ' Zeilen)' : '')
                    + ' – gesamt ' + s.rows_total.toLocaleString('de-DE') + ' Zeilen';
                setTimeout(step, 300);
            } else if (s.status === 'done') {
                document.getElementById('backup-text').innerHTML = '<strong>Fertig:</strong> ' + s.tables_total + ' Tabellen, ' + s.rows_total.toLocaleString('de-DE') + ' Zeilen.';
                setTimeout(function() { window.location = '?site=db-backup'; }, 1500);
            } else {
                document.getElementById('backup-text').innerHTML = '<span class="text-error">Fehler: ' + (s.error || s.status) + '</span>';
            }
        };
        xhr.onerror = function() { retry('Verbindungsfehler'); };
        xhr.send('do=step&backup=' + encodeURIComponent(backupId));
    }
    function retry(reason) {
        errors++;
        if (errors > 5) { document.getElementById('backup-text').innerHTML = '<span class="text-error">' + reason + ' – abgebrochen. Mit „Fortsetzen“ weitermachen.</span>'; return; }
        setTimeout(step, 3000);
    }
    step();
})();
</script>
<?php endif; ?>

<h3>Vorhandene Backups</h3>
<?php
$backups = DatabaseBackupService::listBackups();
if (!count($backups)) {
    echo '<div class="alert alert-info">Noch keine Backups vorhanden.</div>';
} else {
    echo '<table class="table table-striped table-condensed"><thead><tr><th>Backup</th><th>Status</th><th>Tabellen</th><th>Zeilen</th><th>Größe</th><th></th></tr></thead><tbody>';
    foreach ($backups as $b) {
        $status = $b['status'];
        $label = array('done' => 'label-success', 'running' => 'label-info', 'error' => 'label-important');
        echo '<tr><td><strong>' . escapeOutput($b['id']) . '</strong><br><small>' . ($b['started'] ? date('d.m.Y H:i', $b['started']) : '') . ($b['source'] === 'cron' ? ' · automatisch' : '') . '</small></td>';
        echo '<td><span class="label ' . (isset($label[$status]) ? $label[$status] : '') . '">' . escapeOutput($status) . '</span>'
            . (strlen($b['error']) ? '<br><small class="text-error">' . escapeOutput($b['error']) . '</small>' : '') . '</td>';
        echo '<td>' . (int) $b['tables_done'] . ' / ' . (int) $b['tables_total'] . '</td>';
        echo '<td>' . number_format($b['rows_total'], 0, ',', '.') . '</td>';
        echo '<td>' . dbBackupSize($b['size']) . '</td><td style="white-space:nowrap">';
        if ($status === 'done') {
            echo '<a class="btn btn-mini btn-primary" href="db-backup-action.php?do=zip&backup=' . urlencode($b['id']) . '">ZIP laden</a> ';
            echo '<a class="btn btn-mini" href="?site=db-backup&show=' . urlencode($b['id']) . '">Dateien</a> ';
        } elseif ($status === 'running' || $status === 'error') {
            echo '<a class="btn btn-mini btn-info" href="?site=db-backup&action=resume&backup=' . urlencode($b['id']) . '">Fortsetzen</a> ';
        }
        echo '<a class="btn btn-mini btn-danger" href="?site=db-backup&action=delete&backup=' . urlencode($b['id']) . '" onclick="return confirm(\'Backup wirklich löschen?\');">Löschen</a>';
        echo '</td></tr>';
    }
    echo '</tbody></table>';
}

if ($show && DatabaseBackupService::isValidBackupId($show)) {
    echo '<h4>Dateien von ' . escapeOutput($show) . '</h4><table class="table table-condensed"><tbody>';
    foreach (DatabaseBackupService::getFiles($show) as $file) {
        echo '<tr><td><a href="db-backup-action.php?do=download&backup=' . urlencode($show) . '&file=' . urlencode($file['name']) . '">' . escapeOutput($file['name']) . '</a></td><td>' . dbBackupSize($file['size']) . '</td></tr>';
    }
    echo '</tbody></table>';
}
?>
<p class="muted">Aufbewahrung: die letzten <?php try { echo (int) $website->getConfig('db_backup_keep'); } catch (Exception $e) { echo 5; } ?> fertigen Backups.
Automatisches Backup: <code>webservices/db-backup-cron.php?key=…</code> regelmäßig aufrufen (z. B. alle 5 Minuten per Cronjob oder externem Cron-Dienst); der Schlüssel steht in der Einstellung <code>db_backup_cron_key</code>.</p>

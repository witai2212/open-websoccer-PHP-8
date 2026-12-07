<?php
/******************************************************

  This file is part of OpenWebSoccer-Sim.
  CM23 Task 1118 | 18.11.2026 | Datenbank-Backup fuer Shared Hosting

******************************************************/

/**
 * Schrittweiser Datenbank-Export ohne mysqldump/Shell.
 *
 * - Jeder Aufruf von step() arbeitet hoechstens $maxSeconds Sekunden und speichert den Fortschritt
 *   (state.json). Der naechste Aufruf macht dort weiter. Dadurch keine Timeouts auf Shared Hosting.
 * - Pro Tabelle eine oder mehrere gzip-Dateien (NNN_tabelle.partK.sql.gz, je Teil max. ~20 MB SQL),
 *   damit einzelne Dateien auch ueber phpMyAdmin importierbar bleiben.
 * - Zeilen werden per Primaerschluessel seitenweise gelesen (WHERE pk > letzter ORDER BY pk LIMIT n),
 *   bei Tabellen ohne einspaltigen numerischen Schluessel per LIMIT/OFFSET.
 * - Am Ende: Views und Trigger in eigenen Dateien, manifest.json mit Zeilenzahlen und Dateien.
 * - Ablage in generated/backups/<Zeitstempel>/ mit .htaccess (kein Webzugriff). Download nur ueber das Admin-Center.
 */
class DatabaseBackupService {

    const ROWS_PER_QUERY = 1000;
    const ROWS_PER_INSERT = 200;
    const MAX_PART_BYTES = 20971520; // 20 MB unkomprimiertes SQL je Datei

    public static function getBaseDir() {
        return BASE_FOLDER . '/generated/backups';
    }

    private static function cfg(WebSoccer $websoccer, $key, $default) {
        try {
            $value = $websoccer->getConfig($key);
            return ($value === null || $value === '') ? $default : $value;
        } catch (Exception $e) {
            return $default;
        }
    }

    private static function ensureBaseDir() {
        $base = self::getBaseDir();
        if (!is_dir($base) && !@mkdir($base, 0755, TRUE)) {
            throw new Exception('Backup-Ordner kann nicht angelegt werden: ' . $base);
        }
        self::protectDir($base);
        return $base;
    }

    private static function protectDir($dir) {
        if (!file_exists($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order deny,allow\n  Deny from all\n</IfModule>\n");
        }
        if (!file_exists($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '');
        }
    }

    public static function isValidBackupId($backupId) {
        return (bool) preg_match('/^\d{8}_\d{6}$/', (string) $backupId);
    }

    public static function isValidFileName($fileName) {
        return (bool) preg_match('/^[A-Za-z0-9_.\-]+$/', (string) $fileName) && strpos($fileName, '..') === FALSE;
    }

    private static function backupDir($backupId) {
        if (!self::isValidBackupId($backupId)) {
            throw new Exception('Ungueltige Backup-ID');
        }
        return self::getBaseDir() . '/' . $backupId;
    }

    private static function loadState($backupId) {
        $file = self::backupDir($backupId) . '/state.json';
        if (!file_exists($file)) {
            throw new Exception('Backup nicht gefunden: ' . $backupId);
        }
        $state = json_decode(file_get_contents($file), TRUE);
        if (!is_array($state)) {
            throw new Exception('state.json ist beschaedigt');
        }
        return $state;
    }

    private static function saveState($backupId, $state) {
        $file = self::backupDir($backupId) . '/state.json';
        $tmp = $file . '.tmp';
        file_put_contents($tmp, json_encode($state));
        @rename($tmp, $file);
    }

    private static function query(DbConnection $db, $sql) {
        $result = $db->connection->query($sql);
        if ($result === FALSE) {
            throw new Exception('SQL-Fehler: ' . $db->connection->error . ' | ' . substr($sql, 0, 200));
        }
        return $result;
    }

    private static function quoteIdent($name) {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /* ---------------------------------------------------------------
     * Start
     * --------------------------------------------------------------- */

    /**
     * Legt ein neues Backup an.
     *
     * @param bool $skipBackupTables Tabellen mit "backup" im Namen (alte Sicherungskopien) auslassen
     * @param string $source 'admin' oder 'cron'
     */
    public static function startBackup(WebSoccer $websoccer, DbConnection $db, $skipBackupTables = TRUE, $source = 'admin') {
        foreach (self::listBackups() as $backup) {
            if ($backup['status'] === 'running' && $backup['updated'] > time() - 15 * 60) {
                throw new Exception('Es laeuft bereits ein Backup (' . $backup['id'] . ').');
            }
        }

        self::ensureBaseDir();
        $backupId = date('Ymd_His');
        $dir = self::backupDir($backupId);
        if (!@mkdir($dir, 0755)) {
            throw new Exception('Backup-Ordner kann nicht angelegt werden: ' . $dir);
        }
        self::protectDir($dir);

        $tables = array();
        $views = array();
        $result = self::query($db, 'SHOW FULL TABLES');
        while ($row = $result->fetch_row()) {
            if (strtoupper($row[1]) === 'VIEW') {
                $views[] = $row[0];
            } elseif ($skipBackupTables && stripos($row[0], 'backup') !== FALSE) {
                continue;
            } else {
                $tables[] = $row[0];
            }
        }
        $result->free();
        sort($tables);

        $dbName = '';
        $result = self::query($db, 'SELECT DATABASE()');
        if ($row = $result->fetch_row()) {
            $dbName = (string) $row[0];
        }
        $result->free();

        $state = array(
            'id' => $backupId,
            'source' => $source,
            'database' => $dbName,
            'status' => 'running',
            'started' => time(),
            'updated' => time(),
            'finished' => 0,
            'skip_backup_tables' => $skipBackupTables ? 1 : 0,
            'tables' => $tables,
            'views' => $views,
            'table_index' => 0,
            'table' => null,
            'rows_total' => 0,
            'files' => array(),
            'table_stats' => array(),
            'error' => ''
        );
        self::saveState($backupId, $state);
        return $backupId;
    }

    /* ---------------------------------------------------------------
     * Schritt
     * --------------------------------------------------------------- */

    /**
     * Fuehrt einen Arbeitsschritt aus. Liefert den aktuellen Status.
     */
    public static function step(WebSoccer $websoccer, DbConnection $db, $backupId, $maxSeconds = 20) {
        $state = self::loadState($backupId);
        if ($state['status'] !== 'running') {
            return self::summarize($state);
        }

        $lockFile = self::backupDir($backupId) . '/step.lock';
        $lock = fopen($lockFile, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            return self::summarize($state); // anderer Schritt laeuft noch
        }

        @set_time_limit($maxSeconds + 30);
        $deadline = microtime(TRUE) + max(3, (int) $maxSeconds);
        $db->connection->query("SET NAMES utf8mb4");
        $db->connection->query("SET SESSION sql_mode = ''");

        try {
            while (microtime(TRUE) < $deadline) {
                if ($state['table_index'] >= count($state['tables'])) {
                    self::writeViewsAndTriggers($db, $backupId, $state);
                    self::writeManifest($backupId, $state);
                    $state['status'] = 'done';
                    $state['finished'] = time();
                    break;
                }

                $tableName = $state['tables'][$state['table_index']];
                if (!is_array($state['table']) || $state['table']['name'] !== $tableName) {
                    $state['table'] = self::initTable($db, $backupId, $state, $tableName);
                }

                $finished = self::dumpChunk($db, $backupId, $state, $deadline);
                if ($finished) {
                    $state['table_stats'][$tableName] = (int) $state['table']['rows'];
                    $state['table'] = null;
                    $state['table_index']++;
                }
                $state['updated'] = time();
                self::saveState($backupId, $state);
            }
        } catch (Exception $e) {
            $state['status'] = 'error';
            $state['error'] = $e->getMessage();
        }

        $state['updated'] = time();
        self::saveState($backupId, $state);
        flock($lock, LOCK_UN);
        fclose($lock);

        if ($state['status'] === 'done') {
            self::applyRetention($websoccer);
        }
        return self::summarize($state);
    }

    private static function initTable(DbConnection $db, $backupId, &$state, $tableName) {
        $result = self::query($db, 'SHOW CREATE TABLE ' . self::quoteIdent($tableName));
        $row = $result->fetch_row();
        $result->free();
        $createSql = $row[1];

        // Einspaltiger, numerischer Primaerschluessel -> Keyset-Paging
        $pkColumns = array();
        $columnTypes = array();
        $result = self::query($db, 'SHOW COLUMNS FROM ' . self::quoteIdent($tableName));
        while ($col = $result->fetch_assoc()) {
            $columnTypes[$col['Field']] = strtolower($col['Type']);
            if ($col['Key'] === 'PRI') {
                $pkColumns[] = $col['Field'];
            }
        }
        $result->free();

        $pk = null;
        if (count($pkColumns) === 1 && preg_match('/int\b|int\(/', $columnTypes[$pkColumns[0]])) {
            $pk = $pkColumns[0];
        }

        $binaryColumns = array();
        foreach ($columnTypes as $name => $type) {
            if (preg_match('/blob|binary/', $type)) {
                $binaryColumns[] = $name;
            }
        }

        $table = array(
            'name' => $tableName,
            'pk' => $pk,
            'last_pk' => null,
            'offset' => 0,
            'rows' => 0,
            'part' => 1,
            'part_bytes' => 0,
            'binary' => $binaryColumns,
            'header_written' => FALSE
        );

        $header = "-- CM23 Backup " . $state['id'] . " | Tabelle " . $tableName . "\n"
            . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n"
            . "DROP TABLE IF EXISTS " . self::quoteIdent($tableName) . ";\n"
            . $createSql . ";\n\n";
        self::writeToPart($backupId, $state, $table, $header);
        $table['header_written'] = TRUE;
        return $table;
    }

    private static function partFileName($state, $table) {
        return sprintf('%03d_%s.part%02d.sql.gz', $state['table_index'] + 1, $table['name'], $table['part']);
    }

    private static function writeToPart($backupId, &$state, &$table, $sql) {
        if ($table['part_bytes'] > 0 && $table['part_bytes'] + strlen($sql) > self::MAX_PART_BYTES) {
            $table['part']++;
            $table['part_bytes'] = 0;
            // Folgeteile brauchen Verbindungseinstellungen, aber kein CREATE TABLE.
            $sql = "-- CM23 Backup " . $state['id'] . " | Tabelle " . $table['name'] . " (Fortsetzung)\n"
                . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n" . $sql;
        }
        $fileName = self::partFileName($state, $table);
        $gz = gzopen(self::backupDir($backupId) . '/' . $fileName, 'ab6');
        if (!$gz) {
            throw new Exception('Datei kann nicht geschrieben werden: ' . $fileName);
        }
        gzwrite($gz, $sql);
        gzclose($gz);
        $table['part_bytes'] += strlen($sql);
        if (!in_array($fileName, $state['files'])) {
            $state['files'][] = $fileName;
        }
    }

    /**
     * @return bool TRUE wenn die Tabelle fertig ist
     */
    private static function dumpChunk(DbConnection $db, $backupId, &$state, $deadline) {
        $table =& $state['table'];
        $quotedTable = self::quoteIdent($table['name']);

        while (microtime(TRUE) < $deadline) {
            if ($table['pk']) {
                $where = ($table['last_pk'] !== null) ? ' WHERE ' . self::quoteIdent($table['pk']) . ' > ' . (int) $table['last_pk'] : '';
                $sql = 'SELECT * FROM ' . $quotedTable . $where . ' ORDER BY ' . self::quoteIdent($table['pk']) . ' LIMIT ' . self::ROWS_PER_QUERY;
            } else {
                $sql = 'SELECT * FROM ' . $quotedTable . ' LIMIT ' . (int) $table['offset'] . ', ' . self::ROWS_PER_QUERY;
            }

            $result = self::query($db, $sql);
            $fields = $result->fetch_fields();
            $columnList = array();
            foreach ($fields as $field) {
                $columnList[] = self::quoteIdent($field->name);
            }
            $insertPrefix = 'INSERT INTO ' . $quotedTable . ' (' . implode(', ', $columnList) . ") VALUES\n";

            $rowCount = 0;
            $values = array();
            $buffer = '';
            while ($row = $result->fetch_assoc()) {
                $values[] = '(' . self::rowValues($db, $row, $table['binary']) . ')';
                $rowCount++;
                if ($table['pk']) {
                    $table['last_pk'] = $row[$table['pk']];
                }
                if (count($values) >= self::ROWS_PER_INSERT) {
                    $buffer .= $insertPrefix . implode(",\n", $values) . ";\n";
                    $values = array();
                }
            }
            $result->free();
            if (count($values)) {
                $buffer .= $insertPrefix . implode(",\n", $values) . ";\n";
            }
            if (strlen($buffer)) {
                self::writeToPart($backupId, $state, $table, $buffer);
            }

            $table['rows'] += $rowCount;
            $table['offset'] += $rowCount;
            $state['rows_total'] += $rowCount;

            if ($rowCount < self::ROWS_PER_QUERY) {
                return TRUE;
            }
        }
        return FALSE;
    }

    private static function rowValues(DbConnection $db, $row, $binaryColumns) {
        $out = array();
        foreach ($row as $name => $value) {
            if ($value === null) {
                $out[] = 'NULL';
            } elseif (in_array($name, $binaryColumns)) {
                $out[] = strlen($value) ? '0x' . bin2hex($value) : "''";
            } else {
                $out[] = "'" . $db->connection->real_escape_string($value) . "'";
            }
        }
        return implode(',', $out);
    }

    private static function writeViewsAndTriggers(DbConnection $db, $backupId, &$state) {
        $index = count($state['tables']) + 1;

        $sql = "-- CM23 Backup " . $state['id'] . " | Views\nSET NAMES utf8mb4;\n\n";
        foreach ($state['views'] as $view) {
            $result = self::query($db, 'SHOW CREATE VIEW ' . self::quoteIdent($view));
            $row = $result->fetch_row();
            $result->free();
            // DEFINER entfernen, damit der Import auch mit anderem DB-Benutzer klappt
            $create = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/', '', $row[1]);
            $sql .= 'DROP VIEW IF EXISTS ' . self::quoteIdent($view) . ";\n" . $create . ";\n\n";
        }
        $fileName = sprintf('%03d__views.sql.gz', $index);
        file_put_contents(self::backupDir($backupId) . '/' . $fileName, gzencode($sql, 6));
        $state['files'][] = $fileName;

        $sql = "-- CM23 Backup " . $state['id'] . " | Trigger\nSET NAMES utf8mb4;\n\n";
        $result = self::query($db, 'SHOW TRIGGERS');
        $triggers = array();
        while ($row = $result->fetch_assoc()) {
            $triggers[] = $row['Trigger'];
        }
        $result->free();
        foreach ($triggers as $trigger) {
            $result = self::query($db, 'SHOW CREATE TRIGGER ' . self::quoteIdent($trigger));
            $row = $result->fetch_assoc();
            $result->free();
            $create = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/', '', $row['SQL Original Statement']);
            $sql .= 'DROP TRIGGER IF EXISTS ' . self::quoteIdent($trigger) . ";\nDELIMITER $$\n" . $create . "\n$$\nDELIMITER ;\n\n";
        }
        $fileName = sprintf('%03d__triggers.sql.gz', $index + 1);
        file_put_contents(self::backupDir($backupId) . '/' . $fileName, gzencode($sql, 6));
        $state['files'][] = $fileName;
    }

    private static function writeManifest($backupId, $state) {
        $manifest = array(
            'id' => $state['id'],
            'database' => $state['database'],
            'started' => date('c', $state['started']),
            'finished' => date('c'),
            'rows_total' => $state['rows_total'],
            'skip_backup_tables' => $state['skip_backup_tables'],
            'tables' => $state['table_stats'],
            'views' => $state['views'],
            'files' => $state['files'],
            'restore' => 'Dateien in Reihenfolge der Nummern importieren (phpMyAdmin akzeptiert .sql.gz). Trigger-Datei zuletzt.'
        );
        file_put_contents(self::backupDir($backupId) . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    private static function summarize($state) {
        $tableCount = count($state['tables']);
        $done = min($tableCount, (int) $state['table_index']);
        return array(
            'id' => $state['id'],
            'status' => $state['status'],
            'error' => $state['error'],
            'tables_done' => $done,
            'tables_total' => $tableCount,
            'current_table' => is_array($state['table']) ? $state['table']['name'] : '',
            'current_rows' => is_array($state['table']) ? (int) $state['table']['rows'] : 0,
            'rows_total' => (int) $state['rows_total'],
            'percent' => $tableCount ? (int) floor($done * 100 / $tableCount) : 100
        );
    }

    /* ---------------------------------------------------------------
     * Verwaltung
     * --------------------------------------------------------------- */

    public static function listBackups() {
        $base = self::getBaseDir();
        $backups = array();
        if (!is_dir($base)) {
            return $backups;
        }
        foreach (scandir($base) as $entry) {
            if (!self::isValidBackupId($entry) || !is_dir($base . '/' . $entry)) {
                continue;
            }
            $stateFile = $base . '/' . $entry . '/state.json';
            $state = file_exists($stateFile) ? json_decode(file_get_contents($stateFile), TRUE) : null;
            $size = 0;
            foreach (glob($base . '/' . $entry . '/*.sql.gz') as $file) {
                $size += filesize($file);
            }
            $backups[] = array(
                'id' => $entry,
                'status' => is_array($state) ? $state['status'] : 'unknown',
                'source' => is_array($state) && isset($state['source']) ? $state['source'] : '',
                'started' => is_array($state) ? (int) $state['started'] : 0,
                'updated' => is_array($state) ? (int) $state['updated'] : 0,
                'finished' => is_array($state) ? (int) $state['finished'] : 0,
                'rows_total' => is_array($state) ? (int) $state['rows_total'] : 0,
                'tables_total' => is_array($state) ? count($state['tables']) : 0,
                'tables_done' => is_array($state) ? (int) $state['table_index'] : 0,
                'error' => is_array($state) ? $state['error'] : '',
                'size' => $size
            );
        }
        usort($backups, function($a, $b) { return strcmp($b['id'], $a['id']); });
        return $backups;
    }

    public static function getFiles($backupId) {
        $dir = self::backupDir($backupId);
        $files = array();
        foreach (glob($dir . '/*.{sql.gz,json}', GLOB_BRACE) as $file) {
            $name = basename($file);
            if ($name === 'state.json') {
                continue;
            }
            $files[] = array('name' => $name, 'size' => filesize($file));
        }
        usort($files, function($a, $b) { return strcmp($a['name'], $b['name']); });
        return $files;
    }

    public static function getFilePath($backupId, $fileName) {
        if (!self::isValidFileName($fileName)) {
            throw new Exception('Ungueltiger Dateiname');
        }
        $path = self::backupDir($backupId) . '/' . $fileName;
        if (!is_file($path)) {
            throw new Exception('Datei nicht gefunden');
        }
        return $path;
    }

    public static function deleteBackup($backupId) {
        $dir = self::backupDir($backupId);
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                @unlink($dir . '/' . $entry);
            }
        }
        @rmdir($dir);
    }

    /**
     * Behaelt die letzten db_backup_keep (Standard 5) fertigen Backups.
     * Abgebrochene/fehlerhafte Backups aelter als 1 Tag werden entfernt.
     */
    public static function applyRetention(WebSoccer $websoccer) {
        $keep = max(1, (int) self::cfg($websoccer, 'db_backup_keep', 5));
        $done = 0;
        foreach (self::listBackups() as $backup) {
            if ($backup['status'] === 'done') {
                $done++;
                if ($done > $keep) {
                    self::deleteBackup($backup['id']);
                }
            } elseif ($backup['status'] !== 'running' || $backup['updated'] < time() - 86400) {
                if ($backup['updated'] < time() - 86400) {
                    self::deleteBackup($backup['id']);
                }
            }
        }
    }

    /**
     * Laufendes Backup (falls vorhanden) oder ''.
     */
    public static function getRunningBackupId() {
        foreach (self::listBackups() as $backup) {
            if ($backup['status'] === 'running') {
                return $backup['id'];
            }
        }
        return '';
    }

    /**
     * Fuer den Cron-Aufruf: laufendes Backup fortsetzen oder (wenn faellig) neues starten.
     */
    public static function runCron(WebSoccer $websoccer, DbConnection $db, $maxSeconds = 25) {
        $running = self::getRunningBackupId();
        if ($running === '') {
            $intervalHours = max(1, (int) self::cfg($websoccer, 'db_backup_interval_hours', 24));
            $latest = 0;
            foreach (self::listBackups() as $backup) {
                if ($backup['status'] === 'done') {
                    $latest = max($latest, $backup['started']);
                }
            }
            if ($latest > time() - $intervalHours * 3600) {
                return array('status' => 'idle', 'next_due' => date('c', $latest + $intervalHours * 3600));
            }
            $running = self::startBackup($websoccer, $db, TRUE, 'cron');
        }
        return self::step($websoccer, $db, $running, $maxSeconds);
    }
}

?>

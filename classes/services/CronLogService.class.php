<?php
/******************************************************
  CM23 | 2026-12-07 | Revision 1 | Datei-Logging fuer Cron-Skripte

  Schreibt Logs nach generated/logs/<kanal>_JJJJ-MM-TT.log.
  - Format: "2026-12-07 16:15:22 | ERROR | Komponente | Meldung" (+ Datei:Zeile und Stacktrace bei Exceptions)
  - Log-Level ueber Config-Wert "cron_log_level" (DEBUG, INFO, WARNING, ERROR, CRITICAL), Standard INFO
  - Rotation: ueber MAX_FILE_BYTES wird die Tagesdatei nach <datei>.1.log verschoben (alte .1 wird ueberschrieben)
  - Aufbewahrung: Dateien aelter als RETENTION_DAYS werden geloescht
  - captureOutput(): schreibt jede echo-Zeile des Skripts zusaetzlich ins Log (Ausgabe an den Aufrufer bleibt gleich)
  - Fatale Fehler/Abbrueche (z. B. Zeitlimit) werden ueber einen Shutdown-Handler als CRITICAL protokolliert
  - Tokens/Schluessel (sectoken=, key=, token=) werden vor dem Schreiben maskiert

  Der Logger wirft nie selbst Exceptions: schlaegt das Schreiben fehl, geht die Meldung an error_log().
******************************************************/

class CronLogService {

    const MAX_FILE_BYTES = 5242880; // 5 MB
    const RETENTION_DAYS = 14;

    private static $_levels = array('DEBUG' => 10, 'INFO' => 20, 'WARNING' => 30, 'ERROR' => 40, 'CRITICAL' => 50);

    private static $_channel = null;
    private static $_minLevel = 20;
    private static $_startTime = 0;
    private static $_pendingOutput = '';
    private static $_capturing = false;
    private static $_dirChecked = false;
    private static $_lifecycleLevel = 'INFO';

    /**
     * Startet das Logging fuer ein Cron-Skript.
     *
     * @param string $channel Dateiname-Praefix, z. B. "reload_content" (nur a-z, 0-9, _ und -).
     * @param WebSoccer|null $websoccer fuer den optionalen Config-Wert cron_log_level.
     * @param string $lifecycleLevel Level fuer "Lauf gestartet/beendet" (DEBUG fuer sehr haeufige Aufrufe).
     */
    public static function start($channel, $websoccer = null, $lifecycleLevel = 'INFO') {
        try {
            $channel = preg_replace('/[^a-z0-9_\-]/i', '', (string) $channel);
            self::$_channel = strlen($channel) ? $channel : 'cron';
            self::$_startTime = microtime(true);
            self::$_minLevel = self::readConfiguredLevel($websoccer);
            self::$_lifecycleLevel = isset(self::$_levels[strtoupper((string) $lifecycleLevel)]) ? strtoupper((string) $lifecycleLevel) : 'INFO';

            register_shutdown_function(array('CronLogService', 'handleShutdown'));
            self::cleanupOldFiles();
            self::log(self::$_lifecycleLevel, self::$_channel, 'Lauf gestartet');
        } catch (Throwable $e) {
            error_log('[CronLogService] start fehlgeschlagen: ' . $e->getMessage());
        }
    }

    /**
     * Schreibt ab jetzt jede Ausgabezeile (echo) zusaetzlich als INFO ins Log.
     * Die Ausgabe an den Aufrufer wird unveraendert weitergereicht.
     */
    public static function captureOutput() {
        if (self::$_capturing || self::$_channel === null) {
            return;
        }
        // chunk_size 1: Callback nach jeder Ausgabe -> Zeitstempel passen zur jeweiligen Zeile.
        if (@ob_start(array('CronLogService', 'outputCallback'), 1)) {
            self::$_capturing = true;
        }
    }

    /**
     * @internal Callback fuer ob_start().
     */
    public static function outputCallback($buffer, $phase = 0) {
        try {
            self::$_pendingOutput .= (string) $buffer;
            $isFinal = ($phase & PHP_OUTPUT_HANDLER_FINAL) || ($phase & PHP_OUTPUT_HANDLER_END);
            self::writePendingOutputLines($isFinal);
        } catch (Throwable $e) {
            // Logging darf die Ausgabe nie verhindern.
        }
        return $buffer;
    }

    public static function debug($component, $message) { self::log('DEBUG', $component, $message); }
    public static function info($component, $message) { self::log('INFO', $component, $message); }
    public static function warning($component, $message) { self::log('WARNING', $component, $message); }
    public static function error($component, $message) { self::log('ERROR', $component, $message); }
    public static function critical($component, $message) { self::log('CRITICAL', $component, $message); }

    /**
     * Protokolliert eine Exception mit Datei, Zeile und Stacktrace.
     */
    public static function exception($component, $message, $e, $level = 'ERROR') {
        if (!($e instanceof Throwable)) {
            self::log($level, $component, $message);
            return;
        }
        $text = $message . ' [' . get_class($e) . ' in ' . self::shortPath($e->getFile()) . ':' . (int) $e->getLine() . ']'
            . "\nTraceback:\n" . self::shortPath($e->getTraceAsString());
        self::log($level, $component, $text);
    }

    /**
     * Ist das Logging fuer diesen Lauf aktiv? (Services koennen damit optional loggen.)
     */
    public static function isActive() {
        return self::$_channel !== null;
    }

    /**
     * Schreibt einen Eintrag. Ohne vorheriges start() passiert nichts.
     */
    public static function log($level, $component, $message) {
        if (self::$_channel === null) {
            return;
        }
        $level = strtoupper((string) $level);
        if (!isset(self::$_levels[$level])) {
            $level = 'INFO';
        }
        if (self::$_levels[$level] < self::$_minLevel) {
            return;
        }

        $line = date('Y-m-d H:i:s') . ' | ' . $level . ' | ' . self::sanitizeComponent($component) . ' | '
            . self::maskSecrets((string) $message) . "\n";
        self::writeLine($line);
    }

    /**
     * @internal Shutdown-Handler: Restausgabe schreiben, fatale Fehler protokollieren, Laufende markieren.
     */
    public static function handleShutdown() {
        try {
            if (self::$_capturing) {
                while (ob_get_level() > 0) {
                    $status = ob_get_status();
                    $isOurs = isset($status['name']) && strpos((string) $status['name'], 'CronLogService') !== false;
                    @ob_end_flush();
                    if ($isOurs) {
                        break;
                    }
                }
                self::$_capturing = false;
                self::writePendingOutputLines(true);
            }

            $error = error_get_last();
            $fatalTypes = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;
            if ($error && ($error['type'] & $fatalTypes)) {
                self::log('CRITICAL', self::$_channel, 'Lauf abgebrochen: ' . $error['message']
                    . ' [' . self::shortPath($error['file']) . ':' . (int) $error['line'] . ']');
            }

            self::log(self::$_lifecycleLevel, self::$_channel, 'Lauf beendet nach ' . number_format(microtime(true) - self::$_startTime, 1, ',', '') . ' s');
        } catch (Throwable $e) {
            error_log('[CronLogService] Shutdown-Logging fehlgeschlagen: ' . $e->getMessage());
        }
    }

    // ---------------------------------------------------------------------

    private static function writePendingOutputLines($flushRemainder) {
        $parts = explode("\n", self::$_pendingOutput);
        self::$_pendingOutput = array_pop($parts);
        foreach ($parts as $part) {
            $part = rtrim($part, "\r");
            if (trim($part) !== '') {
                self::log('INFO', 'output', $part);
            }
        }
        if ($flushRemainder && trim(self::$_pendingOutput) !== '') {
            self::log('INFO', 'output', rtrim(self::$_pendingOutput, "\r"));
            self::$_pendingOutput = '';
        }
    }

    private static function writeLine($line) {
        $dir = self::getLogDir();
        if ($dir === null) {
            error_log('[CronLogService] ' . rtrim($line));
            return;
        }
        $file = $dir . '/' . self::$_channel . '_' . date('Y-m-d') . '.log';

        clearstatcache(true, $file);
        if (is_file($file) && filesize($file) >= self::MAX_FILE_BYTES) {
            @rename($file, $dir . '/' . self::$_channel . '_' . date('Y-m-d') . '.1.log');
        }

        if (@file_put_contents($file, $line, FILE_APPEND | LOCK_EX) === false) {
            error_log('[CronLogService] ' . rtrim($line));
        }
    }

    private static function getLogDir() {
        $dir = BASE_FOLDER . '/generated/logs';
        if (self::$_dirChecked) {
            return is_dir($dir) ? $dir : null;
        }
        self::$_dirChecked = true;

        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            error_log('[CronLogService] Log-Verzeichnis konnte nicht erstellt werden: ' . $dir);
            return null;
        }
        // Zugriff von aussen sperren (wie generated/season-rollover).
        $htaccess = $dir . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
        }
        $index = $dir . '/index.php';
        if (!is_file($index)) {
            @file_put_contents($index, "<?php http_response_code(403); exit; ?>\n");
        }
        return $dir;
    }

    private static function cleanupOldFiles() {
        $dir = self::getLogDir();
        if ($dir === null) {
            return;
        }
        $limit = time() - self::RETENTION_DAYS * 86400;
        $files = glob($dir . '/*.log');
        if (!is_array($files)) {
            return;
        }
        foreach ($files as $file) {
            if (is_file($file) && filemtime($file) < $limit) {
                @unlink($file);
            }
        }
    }

    private static function readConfiguredLevel($websoccer) {
        $configured = '';
        if ($websoccer !== null) {
            try {
                $configured = strtoupper(trim((string) $websoccer->getConfig('cron_log_level')));
            } catch (Throwable $e) {
                $configured = '';
            }
        }
        return isset(self::$_levels[$configured]) ? self::$_levels[$configured] : self::$_levels['INFO'];
    }

    private static function maskSecrets($text) {
        return preg_replace('/((?:sectoken|token|key|passwor[dt]|password)\s*[=:]\s*)[^&\s"\']+/i', '$1***', $text);
    }

    private static function sanitizeComponent($component) {
        $component = preg_replace('/[\r\n|]+/', ' ', (string) $component);
        return strlen(trim($component)) ? trim($component) : '-';
    }

    private static function shortPath($text) {
        $base = realpath(BASE_FOLDER);
        $text = (string) $text;
        if ($base) {
            $text = str_replace($base . DIRECTORY_SEPARATOR, '', $text);
        }
        return $text;
    }
}
?>

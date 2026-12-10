<?php
/******************************************************

  CM23 Spielplan 2 Saisons | 08.12.2026 | Revision 1
  Admin: laufende Saison ins neue Raster umplanen (Vorschau, Ausführen mit Backup).

******************************************************/

$mainTitle = $i18n->hasMessage('seasonreschedule_navlabel') ? $i18n->getMessage('seasonreschedule_navlabel') : 'Saison umplanen';
echo '<h1>' . escapeOutput($mainTitle) . '</h1>';

if (!$admin['r_admin'] && !$admin['r_demo'] && !$admin[$page['permissionrole']]) {
    throw new Exception($i18n->getMessage('error_access_denied'));
}

ignore_user_abort(true);
set_time_limit(0);

$weekdayNames = array(1 => 'Mo', 2 => 'Di', 3 => 'Mi', 4 => 'Do', 5 => 'Fr', 6 => 'Sa', 7 => 'So');
$fmt = function ($timestamp) use ($weekdayNames) {
    return (int) $timestamp > 0 ? $weekdayNames[(int) date('N', $timestamp)] . ' ' . date('d.m.Y H:i', $timestamp) : '–';
};

$action = isset($_REQUEST['action']) ? preg_replace('/[^a-z_]/', '', (string) $_REQUEST['action']) : '';
$defaultStart = SeasonRolloverScheduleService::nextWeekdayStrictlyAfter($website->getNowAsTimestamp(), 5, 0, 0);
$startInput = isset($_REQUEST['start_date']) ? trim((string) $_REQUEST['start_date']) : date('d.m.Y', $defaultStart);
$weeksInput = isset($_REQUEST['weeks']) ? max(0, min(60, (int) $_REQUEST['weeks'])) : 0;

$errors = array();
$plan = null;
$applyResult = null;

try {
    $startFriday = SeasonRolloverScheduleService::parseGermanDate($startInput, 0, 0);
    if ((int) date('N', $startFriday) !== 5) {
        $startFriday = SeasonRolloverScheduleService::nextWeekday($startFriday, 5, 0, 0);
        $startInput = date('d.m.Y', $startFriday);
    }

    if ($action === 'apply') {
        if (empty($_POST['confirm_apply'])) {
            throw new Exception('Die Umplanung wurde nicht bestätigt.');
        }
        $applyResult = SeasonRescheduleDataService::apply($website, $db, $startFriday, $weeksInput, !empty($_POST['skip_backup']));
        $plan = $applyResult['plan'];
    } else if ($action === 'preview' || $action === 'sql') {
        $plan = SeasonRescheduleDataService::buildPlan($website, $db, $startFriday, $weeksInput);
    }
} catch (Exception $e) {
    $errors[] = $e->getMessage();
}

echo '<div class="alert alert-info">Verschiebt alle <strong>offenen</strong> Liga- und Pokalspiele der laufenden Saison ins neue Raster: '
    . 'Liga Sa/Mo bzw. So/Di (ein Spieltag an einem Tag, Anstoßzeit je Liga), Mi CL + Libertadores, Do EL + Sudamericana + Concacaf, Fr nationaler Pokal (je Land gestaffelt). '
    . 'Gespielte, laufende und in den nächsten 2 Stunden beginnende Spiele bleiben unverändert. '
    . 'Vor dem Ausführen wird automatisch ein Datenbank-Backup erstellt (Wiederherstellung im Saisonwechsel-Assistenten).</div>';

foreach ($errors as $error) {
    echo '<div class="alert alert-error">' . escapeOutput($error) . '</div>';
}

if ($applyResult) {
    echo '<div class="alert alert-success"><strong>Umplanung ausgeführt.</strong> '
        . (int) $plan['summary']['league_matches'] . ' Ligaspiele, ' . (int) $plan['summary']['cup_matches'] . ' Pokalspiele und '
        . (int) $plan['summary']['cup_rounds'] . ' Pokalrunden verschoben. Abgesagte Freundschaftsspiele: ' . (int) $applyResult['friendlies_cancelled']
        . '. Backup: ' . (strlen($applyResult['backup_id']) ? '<code>' . escapeOutput($applyResult['backup_id']) . '</code>' : 'übersprungen (eigenes Backup)') . '</div>';
}

// Formular
echo '<form action="' . htmlspecialchars($_SERVER['PHP_SELF'], ENT_QUOTES, 'UTF-8') . '" method="post" class="form-horizontal">';
echo '<input type="hidden" name="site" value="' . escapeOutput($site) . '">';
echo '<div class="control-group"><label class="control-label" for="start_date">Start (Freitag der ersten Spielwoche)</label><div class="controls"><input type="text" id="start_date" name="start_date" value="' . escapeOutput($startInput) . '"> <span class="help-inline">TT.MM.JJJJ, Ligaspiele ab dem Samstag danach</span></div></div>';
echo '<div class="control-group"><label class="control-label" for="weeks">Ligawochen bis Saisonende</label><div class="controls"><input type="number" id="weeks" name="weeks" min="0" max="60" value="' . (int) $weeksInput . '"> <span class="help-inline">0 = automatisch (größte Liga bis 24 Teams mit 2 Spieltagen pro Woche)</span></div></div>';
echo '<div class="form-actions"><button type="submit" name="action" value="preview" class="btn">Vorschau</button></div>';
echo '</form>';

if (!$plan) {
    return;
}

// Zusammenfassung
echo '<h3>' . ($applyResult ? 'Ausgeführter Plan' : 'Vorschau') . '</h3>';
echo '<table class="table table-bordered table-condensed" style="width:auto"><tbody>';
$rows = array(
    'Erster Ligatag' => $weekdayNames[6] . ' ' . date('d.m.Y', SeasonRolloverScheduleService::addDays($plan['start_friday'], 1, 0, 0)),
    'Ligawochen' => (int) $plan['weeks'] . (isset($plan['auto_weeks']) && (int) $plan['auto_weeks'] !== (int) $plan['weeks'] ? ' (automatisch wären ' . (int) $plan['auto_weeks'] . ')' : ' (automatisch)'),
    'Letzter Ligatag' => isset($plan['league_end']) ? date('d.m.Y', $plan['league_end']) : '–',
    'Nationale Pokalfinals' => isset($plan['national_cup_final']) ? date('d.m.Y', $plan['national_cup_final']) : '–',
    'Ligaspiele verschoben' => (int) $plan['summary']['league_matches'],
    'Pokalspiele verschoben' => (int) $plan['summary']['cup_matches'],
    'Pokalrunden neu terminiert' => (int) $plan['summary']['cup_rounds'],
    'Spiele pro Tag (Ø / max)' => (int) $plan['load']['avg_day'] . ' / ' . (int) $plan['load']['max_day'],
    'Max. Spiele mit gleicher Anstoßzeit' => (int) $plan['load']['max_hour']
);
foreach ($rows as $label => $value) {
    echo '<tr><th>' . escapeOutput($label) . '</th><td>' . escapeOutput($value) . '</td></tr>';
}
echo '</tbody></table>';

foreach ($plan['errors'] as $error) {
    echo '<div class="alert alert-error">' . escapeOutput($error) . '</div>';
}
foreach ($plan['warnings'] as $warning) {
    echo '<div class="alert">' . escapeOutput($warning) . '</div>';
}

// SQL-Skript für phpMyAdmin
$canApply = (!$applyResult && !count($plan['errors']) && ((int) $plan['summary']['league_matches'] + (int) $plan['summary']['cup_matches']) > 0);
if ($canApply && $action === 'sql') {
    $sql = SeasonRescheduleDataService::buildSql($website, $plan);
    $fileName = 'cm23_saison_umplanen_' . date('Ymd_Hi') . '.sql';
    echo '<div class="well"><h4>SQL-Skript für phpMyAdmin</h4>';
    echo '<p><strong>1.</strong> Backup machen. <strong>2.</strong> Auf „SQL-Datei herunterladen“ klicken. '
        . '<strong>3.</strong> In phpMyAdmin die Datenbank wählen → Reiter „Importieren“ → Datei auswählen → „OK“. '
        . 'Alternativ den Text unten kopieren und im Reiter „SQL“ einfügen.</p>';
    echo '<p><button type="button" class="btn btn-primary" id="downloadSql">SQL-Datei herunterladen</button> '
        . '<span class="muted">' . escapeOutput($fileName) . ', ' . number_format(strlen($sql) / 1024, 0, ',', '.') . ' KB</span></p>';
    echo '<textarea id="rescheduleSql" readonly style="width:100%;height:240px;font-family:monospace;font-size:11px">' . htmlspecialchars($sql, ENT_QUOTES, 'UTF-8') . '</textarea>';
    echo '<script>document.getElementById("downloadSql").onclick=function(){var b=new Blob([document.getElementById("rescheduleSql").value],{type:"text/plain"});'
        . 'var a=document.createElement("a");a.href=URL.createObjectURL(b);a.download=' . json_encode($fileName) . ';document.body.appendChild(a);a.click();document.body.removeChild(a);};</script>';
    echo '</div>';
} else if ($canApply) {
    echo '<form action="' . htmlspecialchars($_SERVER['PHP_SELF'], ENT_QUOTES, 'UTF-8') . '" method="post" style="margin-bottom:10px">';
    echo '<input type="hidden" name="site" value="' . escapeOutput($site) . '">';
    echo '<input type="hidden" name="action" value="sql">';
    echo '<input type="hidden" name="start_date" value="' . escapeOutput($startInput) . '">';
    echo '<input type="hidden" name="weeks" value="' . (int) $weeksInput . '">';
    echo '<button type="submit" class="btn btn-primary">SQL-Skript für phpMyAdmin erzeugen</button> <span class="muted">empfohlen auf dem Shared Host</span>';
    echo '</form>';
}

// Ausführen
if ($canApply && $action !== 'sql') {
    echo '<form action="' . htmlspecialchars($_SERVER['PHP_SELF'], ENT_QUOTES, 'UTF-8') . '" method="post" class="well">';
    echo '<input type="hidden" name="site" value="' . escapeOutput($site) . '">';
    echo '<input type="hidden" name="action" value="apply">';
    echo '<input type="hidden" name="start_date" value="' . escapeOutput($startInput) . '">';
    echo '<input type="hidden" name="weeks" value="' . (int) $weeksInput . '">';
    echo '<label class="checkbox"><input type="checkbox" name="skip_backup" value="1"> Ich habe gerade mit dem DB-Backup-Tool gesichert – internes Backup überspringen (schneller, empfohlen auf dem Shared Host)</label>';
    echo '<label class="checkbox"><input type="checkbox" name="confirm_apply" value="1" required> Ja, die offenen Spiele wie in der Vorschau verschieben.</label> ';
    echo '<button type="submit" class="btn btn-danger">Umplanung ausführen</button>';
    echo '</form>';
}

// Ligen
echo '<h4>Ligen</h4><table class="table table-striped table-condensed"><thead><tr><th>Liga</th><th>Teams</th><th>Muster</th><th>Anstoß</th><th>Spieltage/Woche</th><th>Restspieltage</th><th>Neuer erster / letzter Termin</th></tr></thead><tbody>';
foreach ($plan['leagues'] as $league) {
    $first = reset($league['matchdays']);
    $last = end($league['matchdays']);
    echo '<tr><td>' . escapeOutput($league['league_name']) . '</td><td>' . (int) $league['team_count'] . '</td><td>' . ($league['pattern'] === 'B' ? 'So/Di' : 'Sa/Mo') . '</td><td>'
        . escapeOutput($league['kickoff']) . '</td><td>' . (int) $league['per_week'] . '</td><td>' . count($league['matchdays']) . ' (ab ' . (int) $first['matchday'] . '.)</td><td>'
        . escapeOutput($fmt($first['new'])) . ' / ' . escapeOutput($fmt($last['new'])) . '</td></tr>';
}
echo '</tbody></table>';

// Pokale
echo '<h4>Pokale</h4><table class="table table-striped table-condensed"><thead><tr><th>Pokal</th><th>Tag</th><th>Anstoß</th><th>Offene Spiele</th><th>Neue Termine</th></tr></thead><tbody>';
$typeLabels = array('national' => 'Fr', 'wednesday' => 'Mi', 'thursday' => 'Do');
foreach ($plan['cups'] as $cup) {
    echo '<tr><td>' . escapeOutput($cup['cup']) . '</td><td>' . escapeOutput($typeLabels[$cup['type']]) . '</td><td>' . escapeOutput($cup['kickoff']) . '</td><td>'
        . (int) $cup['open_matches'] . '</td><td>' . escapeOutput($cup['dates']) . '</td></tr>';
}
echo '</tbody></table>';

// Last pro Tag
echo '<h4>Spiele pro Tag</h4><table class="table table-condensed" style="width:auto"><tbody>';
foreach ($plan['load']['days'] as $day => $count) {
    $ts = strtotime($day);
    echo '<tr><td>' . escapeOutput($weekdayNames[(int) date('N', $ts)] . ' ' . date('d.m.Y', $ts)) . '</td><td style="text-align:right">' . (int) $count . '</td></tr>';
}
echo '</tbody></table>';
?>

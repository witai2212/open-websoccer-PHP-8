<?php
/******************************************************

  CM23 Task 1206 | CPU-Wirtschaft: Schattenmodus starten und auswerten

******************************************************/

if (!$admin['r_admin'] && !$admin['r_demo']) {
    echo '<p>' . $i18n->getMessage('error_access_denied') . '</p>';
    exit;
}

function ceMoney($amount) {
    return number_format((int) round($amount), 0, ',', '.');
}

function ceMsg($i18n, $key, $fallback) {
    return $i18n->hasMessage($key) ? $i18n->getMessage($key) : $fallback;
}

$strategyLabels = array('ausbildung' => 'Ausbildungsverein', 'etabliert' => 'Etabliert', 'angriff' => 'Angriff', 'sparkurs' => 'Sparkurs');
$errorMessage = '';
$initResult = NULL;
$openingResult = NULL;

try {
    if (isset($_POST['ce_action']) && $_POST['ce_action'] == 'init') {
        if ($admin['r_demo']) {
            throw new Exception('Demo-Admins dürfen keine Änderungen ausführen.');
        }
        if (!isset($_POST['confirm_init']) || $_POST['confirm_init'] != '1') {
            throw new Exception('Bitte bestätigen, dass der Schattenlauf (neu) gestartet werden soll.');
        }
        $initResult = ComputerEconomyDataService::initializeShadow($website, $db);
    } elseif (isset($_POST['ce_action']) && $_POST['ce_action'] == 'opening') {
        // CM23 Task 1207: einmalige Saisoneroeffnung beim Wechsel auf live
        if ($admin['r_demo']) {
            throw new Exception('Demo-Admins dürfen keine Änderungen ausführen.');
        }
        if (!isset($_POST['confirm_opening']) || $_POST['confirm_opening'] != '1') {
            throw new Exception('Bitte bestätigen, dass die Saisoneröffnung echt gebucht werden soll.');
        }
        $openingResult = ComputerEconomyDataService::bookSeasonOpening($website, $db, (int) $admin['id']);
    }
} catch (Exception $e) {
    $errorMessage = $e->getMessage();
}

$columnsOk = ComputerEconomyDataService::hasClubColumns($website, $db);
$eval = ComputerEconomyDataService::getEvaluation($website, $db);
$mode = ComputerEconomyDataService::getMode($website);
$noTransactions = (bool) $website->getConfig('no_transactions_for_teams_without_user');
$liveChecks = ComputerEconomyDataService::getLiveChecks($website, $db);
?>

<h1><?php echo ceMsg($i18n, 'cpu_economy_title', 'CPU-Wirtschaft (Schattenmodus)'); ?></h1>
<p>Im Schattenmodus werden alle Buchungen, die für CPU-Vereine heute verworfen werden, in einer eigenen Tabelle mitgeschrieben.
Jeder CPU-Verein startet mit seinem berechneten Startkapital. Echtes Konto, Budget und Spiel bleiben unverändert.</p>

<?php if ($errorMessage) { echo createErrorMessage('Fehler', escapeOutput($errorMessage)); } ?>
<?php if ($openingResult) { echo createSuccessMessage('Saisoneröffnung gebucht', (int) $openingResult['clubs'] . ' CPU-Vereine, Gutschriften ' . ceMoney($openingResult['credited']) . ', Abbuchungen ' . ceMoney($openingResult['debited'])); } ?>
<?php if ($initResult) { echo createSuccessMessage('Schattenlauf gestartet', (int) $initResult['clubs'] . ' CPU-Vereine, Startkapital gesamt ' . ceMoney($initResult['start_capital_total'])); } ?>

<h3>Status</h3>
<table class="table table-bordered table-condensed" style="width:auto">
    <tr><th>Modus (<code>cpu_economy_mode</code>)</th><td><?php echo escapeOutput($mode); ?><?php if ($mode != 'shadow') { ?> <span class="label label-warning">Für den Schattenlauf in den Einstellungen auf „Schattenmodus“ stellen</span><?php } ?></td></tr>
    <tr><th>CPU-Buchungen verwerfen (<code>no_transactions_for_teams_without_user</code>)</th><td><?php echo $noTransactions ? 'ja' : '<span class="label label-important">nein – im Schattenmodus muss das „ja“ bleiben</span>'; ?></td></tr>
    <tr><th>Neue Felder in <code>cm23_verein</code></th><td><?php echo $columnsOk ? 'vorhanden' : '<span class="label label-important">fehlen – sql/task1206_1_schema.sql ausführen</span>'; ?></td></tr>
    <tr><th>Schattenlauf gestartet</th><td><?php echo $eval['started_at'] ? date('d.m.Y H:i', $eval['started_at']) . ' (' . (int) $eval['clubs'] . ' Vereine)' : 'noch nicht'; ?></td></tr>
</table>

<form method="post" action="index.php" class="form-inline" onsubmit="return confirm('Schattenlauf starten? Ein laufender Schattenlauf wird dabei gelöscht und neu begonnen.');">
    <input type="hidden" name="site" value="<?php echo escapeOutput($site); ?>">
    <input type="hidden" name="ce_action" value="init">
    <label class="checkbox"><input type="checkbox" name="confirm_init" value="1"> Schattenlauf <?php echo $eval['started_at'] ? 'neu ' : ''; ?>starten (Vereinsgröße, Strategie und Startkapital neu berechnen)</label>
    <button type="submit" class="btn btn-primary"<?php if (!$columnsOk) echo ' disabled="disabled"'; ?>>Starten</button>
</form>

<h3>Live-Start (Phase 2)</h3>
<p>Erst nach der Auswertung des Schattenlaufs. Die Saisoneröffnung setzt jeden CPU-Verein einmalig auf sein Startkapital
(Differenz zum heutigen Budget als Buchung „Saisoneröffnung“). Ab Modus „live“ gibt es außerdem TV-Geld und den Investor für alle Vereine.</p>
<table class="table table-bordered table-condensed" style="width:auto">
    <tr><th>1. Modus „live“</th><td><?php echo $liveChecks['mode_live'] ? 'ja' : '<span class="label label-warning">nein</span>'; ?></td></tr>
    <tr><th>2. „Vereine ohne Manager sollen weder Einnahmen noch Ausgaben haben“ aus</th><td><?php echo $liveChecks['transactions_on'] ? 'ja' : '<span class="label label-warning">nein</span>'; ?></td></tr>
    <tr><th>3. CPU-Grundbudget (empfohlen 1.000.000)</th><td><?php echo ceMoney($liveChecks['floor']); ?><?php if ($liveChecks['floor'] > 1000000) { ?> <span class="label label-warning">noch höher als 1 Mio.</span><?php } ?></td></tr>
    <tr><th>Saisoneröffnung gebucht</th><td><?php echo $liveChecks['opening_done'] ? date('d.m.Y H:i', $liveChecks['opening_done']) : 'noch nicht'; ?></td></tr>
</table>
<?php if (!$liveChecks['opening_done']) { ?>
<form method="post" action="index.php" class="form-inline" onsubmit="return confirm('Saisoneröffnung jetzt ECHT buchen? Das ändert die Budgets aller CPU-Vereine und lässt sich nur per Backup zurücknehmen.');">
    <input type="hidden" name="site" value="<?php echo escapeOutput($site); ?>">
    <input type="hidden" name="ce_action" value="opening">
    <label class="checkbox"><input type="checkbox" name="confirm_opening" value="1"> Saisoneröffnung echt buchen (Backup gezogen)</label>
    <button type="submit" class="btn btn-danger"<?php if (!$liveChecks['mode_live'] || !$liveChecks['transactions_on'] || !$liveChecks['columns']) echo ' disabled="disabled"'; ?>>Saisoneröffnung buchen</button>
</form>
<?php } ?>

<?php // CM23 Task 1208: Saisonbudgets im Modus live
if ($mode == 'live' && class_exists('ComputerEconomyManagerService')) {
    $budgetRows = ComputerEconomyManagerService::getBudgetOverview($website, $db); ?>
<h3>Saisonbudgets (live)</h3>
<?php if (!count($budgetRows)) { ?>
<p>Noch keine Budgets. Sie entstehen beim nächsten Tageslauf (reload_content, einmal täglich).</p>
<?php } else { ?>
<table class="table table-bordered table-striped table-condensed">
    <thead><tr><th>Strategie</th><th>Vereine</th><th>Erwartete Einnahmen</th><th>Budget</th><th>Topf Gehalt</th><th>Topf Transfer</th><th>Topf Infrastruktur</th><th>Topf Jugend</th><th>Transfer netto ausgegeben</th><th>Infrastruktur ausgegeben</th><th>Kontostand gesamt</th><th>im Minus</th></tr></thead>
    <tbody><?php foreach ($budgetRows as $row) { ?>
        <tr>
            <td><?php echo escapeOutput(isset($strategyLabels[$row['strategy']]) ? $strategyLabels[$row['strategy']] : $row['strategy']); ?></td>
            <td><?php echo (int) $row['clubs']; ?></td>
            <td style="text-align:right"><?php echo ceMoney($row['expected']); ?></td>
            <td style="text-align:right"><?php echo ceMoney($row['total']); ?></td>
            <td style="text-align:right"><?php echo ceMoney($row['pot_salary']); ?></td>
            <td style="text-align:right"><?php echo ceMoney($row['pot_transfer']); ?></td>
            <td style="text-align:right"><?php echo ceMoney($row['pot_infra']); ?></td>
            <td style="text-align:right"><?php echo ceMoney($row['pot_youth']); ?></td>
            <td style="text-align:right"><?php echo ceMoney($row['spent_transfer']); ?></td>
            <td style="text-align:right"><?php echo ceMoney($row['spent_infra']); ?></td>
            <td style="text-align:right"><?php echo ceMoney($row['cash']); ?></td>
            <td><?php echo (int) $row['negative']; ?></td>
        </tr>
    <?php } ?></tbody>
</table>
<?php } } ?>

<?php if ($eval['clubs']) { $t = $eval['totals']; ?>

<h3>Gesamt</h3>
<table class="table table-bordered table-condensed" style="width:auto">
    <tr><th>Startkapital aller CPU-Vereine</th><td style="text-align:right"><?php echo ceMoney($t['start']); ?></td></tr>
    <tr><th>Schattenbuchungen seit Start</th><td style="text-align:right"><?php echo ceMoney($t['shadow']); ?></td></tr>
    <tr><th>Echte CPU-Buchungen seit Start (Akademie u. a., ohne Grundfinanzierung)</th><td style="text-align:right"><?php echo ceMoney($t['real']); ?></td></tr>
    <tr><th>Geschätzter Stand inkl. TV-Geld, Investor, Sponsor-Schätzung</th><td style="text-align:right"><?php echo ceMoney($t['estimated']); ?></td></tr>
    <tr><th>Zum Vergleich: heutige CPU-Budgets (mit Grundfinanzierung)</th><td style="text-align:right"><?php echo ceMoney($t['current_budget']); ?></td></tr>
    <tr><th>Zum Vergleich: Median-Budget User-Vereine (<?php echo (int) $t['human_clubs']; ?>)</th><td style="text-align:right"><?php echo ceMoney($t['human_median_budget']); ?></td></tr>
</table>

<h3>Nach Liga-Ebene</h3>
<p>„Stand“ = Startkapital + Schattenbuchungen + echte CPU-Buchungen. „Geschätzt“ zählt zusätzlich ein, was es im Spiel noch nicht gibt: TV-Geld, Investor (Superclubs) und einen Sponsor für Vereine ohne Sponsor (Ligadurchschnitt pro Spiel).</p>
<table class="table table-bordered table-striped table-condensed">
    <thead><tr><th>Ebene</th><th>Vereine</th><th>Median Start</th><th>Median Stand</th><th>Median geschätzt</th><th>Stand &lt; 0</th><th>Stand &lt; Reserve</th><th>Geschätzt &lt; 0</th><th>Geschätzt &lt; Reserve</th></tr></thead>
    <tbody>
    <?php foreach ($eval['divisions'] as $d => $div) { ?>
        <tr>
            <td><?php echo $d >= 4 ? '4. Liga und tiefer' : $d . '. Liga'; ?></td>
            <td><?php echo (int) $div['clubs']; ?></td>
            <td style="text-align:right"><?php echo ceMoney($div['median_start']); ?></td>
            <td style="text-align:right"><?php echo ceMoney($div['median_balance']); ?></td>
            <td style="text-align:right"><?php echo ceMoney($div['median_estimated']); ?></td>
            <td><?php echo (int) $div['below_zero']; ?></td>
            <td><?php echo (int) $div['below_reserve']; ?></td>
            <td><?php echo (int) $div['below_zero_est']; ?></td>
            <td><?php echo (int) $div['below_reserve_est']; ?></td>
        </tr>
    <?php } ?>
    </tbody>
</table>

<div class="row-fluid">
    <div class="span6">
        <h3>Schattenbuchungen nach Art</h3>
        <table class="table table-bordered table-condensed">
            <thead><tr><th>Verwendung</th><th>Anzahl</th><th>Summe</th></tr></thead>
            <tbody><?php foreach ($eval['shadow_subjects'] as $row) { ?>
                <tr><td><?php echo escapeOutput(ceMsg($i18n, $row['verwendung'], $row['verwendung'])); ?></td><td><?php echo (int) $row['cnt']; ?></td><td style="text-align:right"><?php echo ceMoney($row['amount']); ?></td></tr>
            <?php } ?></tbody>
        </table>
    </div>
    <div class="span6">
        <h3>Echte CPU-Buchungen seit Start</h3>
        <table class="table table-bordered table-condensed">
            <thead><tr><th>Verwendung</th><th>Anzahl</th><th>Summe</th></tr></thead>
            <tbody><?php foreach ($eval['real_subjects'] as $row) { ?>
                <tr><td><?php echo escapeOutput(ceMsg($i18n, $row['verwendung'], $row['verwendung'])); ?></td><td><?php echo (int) $row['cnt']; ?></td><td style="text-align:right"><?php echo ceMoney($row['amount']); ?></td></tr>
            <?php } ?></tbody>
        </table>
    </div>
</div>

<h3>25 Vereine mit dem geringsten Abstand zur Reserve</h3>
<table class="table table-bordered table-striped table-condensed">
    <thead><tr><th>Verein</th><th>Ebene</th><th>Größe</th><th>Strategie</th><th>Ligaspiele</th><th>Start</th><th>Schatten</th><th>Echt</th><th>TV</th><th>Investor</th><th>Sponsor (geschätzt)</th><th>Geschätzt</th><th>Reserve</th></tr></thead>
    <tbody><?php foreach ($eval['worst'] as $row) { ?>
        <tr>
            <td><?php echo escapeOutput($row['name']); ?></td>
            <td><?php echo (int) $row['division']; ?></td>
            <td><?php echo (int) $row['club_size']; ?></td>
            <td><?php echo escapeOutput(isset($strategyLabels[$row['strategy']]) ? $strategyLabels[$row['strategy']] : $row['strategy']); ?></td>
            <td><?php echo (int) $row['matches']; ?></td>
            <td style="text-align:right"><?php echo ceMoney($row['start']); ?></td>
            <td style="text-align:right"><?php echo ceMoney($row['shadow']); ?></td>
            <td style="text-align:right"><?php echo ceMoney($row['real']); ?></td>
            <td style="text-align:right"><?php echo ceMoney($row['tv']); ?></td>
            <td style="text-align:right"><?php echo ceMoney($row['investor']); ?></td>
            <td style="text-align:right"><?php echo ceMoney($row['sponsor_est']); ?></td>
            <td style="text-align:right"><strong><?php echo ceMoney($row['estimated']); ?></strong></td>
            <td style="text-align:right"><?php echo ceMoney($row['reserve']); ?></td>
        </tr>
    <?php } ?></tbody>
</table>

<?php } ?>

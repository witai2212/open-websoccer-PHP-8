<?php
define('BASE_FOLDER', __DIR__ .'/..');
include(BASE_FOLDER . '/admin/config/global.inc.php');

// CM23 Task 1102: simulation runs via the cron job (reload_content.php). This page needs the security token too.
$expectedToken = (string) $website->getConfig('webjobexecution_key');
$givenToken = isset($_GET['sectoken']) ? (string) $_GET['sectoken'] : '';
if ($expectedToken === '' || !hash_equals($expectedToken, $givenToken)) {
    die('Invalid or missing security token. Matches are simulated by the cron job (reload_content.php).');
}


$page = $_SERVER['PHP_SELF'] . '?sectoken=' . urlencode($givenToken); // CM23 Task 1102: keep token on refresh
$sec = "3";
?>
<html>
    <head>
    <meta http-equiv="refresh" content="<?php echo $sec?>;URL='<?php echo $page?>'">
    </head>
    <body>
    <?php
		echo $sec ." - ". date('h:i:s');
		echo"<br>";
        MatchSimulationExecutor::simulateOpenMatches($website, $db);
        //echo time();
    ?>
    </body>
</html>
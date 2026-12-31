<?php
/**
 * zenX House Cleaning scheduled job.
 *
 *   php zenx_house_cleaning_cron.php          counts only, changes nothing
 *   php zenx_house_cleaning_cron.php --run    cleans the tasks set to Automatic
 *
 * Run it daily. The path contains the version folder, so update the
 * schedule after an upgrade.
 *
 * @license GNU General Public License v2.0
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Command line only.\n");
}
$zhcRun = in_array('--run', $argv, true);
chdir(dirname(__DIR__, 4));
$_SERVER += ['HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'zenX House Cleaning cron', 'REQUEST_METHOD' => 'GET'];
require 'includes/application_top.php';
require_once dirname(__DIR__) . '/admin/includes/classes/ZenxHouseCleaning.php';

$zhcInstalled = $db->Execute("SELECT status FROM " . DB_PREFIX . "plugin_control WHERE unique_key = 'ZenxHouseCleaning'");
if ($zhcInstalled->EOF || (int)$zhcInstalled->fields['status'] !== 1) {
    exit("zenX House Cleaning is not installed and enabled.\n");
}
if (!$zhcRun) {
    foreach (ZenxHouseCleaning::tasks() as $key => $task) {
        echo $task['label'] . ': ' . ZenxHouseCleaning::count($key) . (ZenxHouseCleaning::isAuto($key) ? ' (automatic)' : '') . "\n";
    }
    exit("Counts only. Nothing changed.\n");
}
if (ZenxHouseCleaning::setting('ZENX_HC_CRON_ENABLED') !== '1') {
    exit("Scheduled cleaning is off. Nothing changed.\n");
}
$zhcLines = ZenxHouseCleaning::runAutomatic('cron');
echo ($zhcLines ? implode("\n", $zhcLines) : 'Nothing to clean.') . "\n";
if ($zhcLines && ZenxHouseCleaning::setting('ZENX_HC_EMAIL_ON') === '1') {
    $zhcTo = ZenxHouseCleaning::setting('ZENX_HC_EMAIL_TO') ?: STORE_OWNER_EMAIL_ADDRESS;
    $zhcText = implode("\n", $zhcLines);
    zen_mail($zhcTo, $zhcTo, STORE_NAME . ': house cleaning summary', $zhcText, STORE_NAME, EMAIL_FROM, ['EMAIL_MESSAGE_HTML' => nl2br(htmlspecialchars($zhcText))], 'default');
}

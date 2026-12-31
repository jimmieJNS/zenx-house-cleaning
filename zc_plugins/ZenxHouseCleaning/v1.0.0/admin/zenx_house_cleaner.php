<?php
/**
 * Tools > zenX House Cleaning.
 * @license GNU General Public License v2.0
 */
require 'includes/application_top.php';
require_once __DIR__ . '/includes/classes/ZenxHouseCleaning.php';
ZenxHouseCleaning::ensureSchema();

$HC = 'ZenxHouseCleaning';
$actor = 'admin#' . (int)($_SESSION['admin_id'] ?? 0);
$zhcE = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$zhcStr = static fn($v) => is_string($v) ? $v : '';
$zhcUrl = static fn(string $q = '') => zen_href_link(FILENAME_ZENX_HOUSE_CLEANER, $q);
$zhcTabs = ['clean' => 'Clean up', 'held' => 'Restore', 'health' => 'Health report', 'rules' => 'My own rules', 'settings' => 'Settings', 'history' => 'History'];
$zhcTab = isset($zhcTabs[$zhcStr($_GET['tab'] ?? '')]) ? $_GET['tab'] : 'clean';
$zhcTasks = $HC::tasks();
$zhcReview = isset($zhcTasks[$zhcStr($_GET['task'] ?? '')]) ? $_GET['task'] : '';

// Downloads of saved CSV files.
if (isset($_GET['csv'])) {
    $file = $HC::storeDir('exports') . '/' . basename($zhcStr($_GET['csv']));
    if (substr($file, -4) === '.csv' && is_file($file)) {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . basename($file) . '"');
        readfile($file);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_SESSION['securityToken'], $_POST['securityToken']) || !hash_equals((string)$_SESSION['securityToken'], $zhcStr($_POST['securityToken']))) {
        $messageStack->add_session('Nothing was changed: please reload the page and try again.', 'error');
        zen_redirect($zhcUrl());
    }
    $do = $zhcStr($_POST['do'] ?? '');
    $key = isset($zhcTasks[$zhcStr($_POST['task'] ?? '')]) ? $_POST['task'] : '';
    $ids = array_values(array_filter((array)($_POST['ids'] ?? []), 'is_string'));
    $back = 'tab=' . $zhcTab;
    @set_time_limit(300);
    if ($key !== '') {
        $back = 'task=' . $key;
    }
    if ($do === 'clean' && $key !== '') {
        if ($ids === []) {
            $messageStack->add_session('Tick at least one item first.', 'warning');
        } else {
            $r = $HC::clean($key, $actor, $ids);
            $messageStack->add_session($r['done'] . ' cleaned.' . ($r['failed'] ? ' ' . $r['failed'] . ' left alone (changed, or no copy could be made).' : ''), $r['failed'] ? 'warning' : 'success');
        }
    } elseif ($do === 'keep' && $key !== '') {
        $n = 0;
        foreach ($HC::eligible($key, 100000) as $item) {
            if (in_array($item['id'], $ids, true)) {
                $HC::keep($key, $item);
                $n++;
            }
        }
        $messageStack->add_session($n . ' will always be kept.', 'success');
    } elseif ($do === 'unkeep' && $key !== '') {
        foreach ($ids as $id) {
            $HC::unkeep($key, $id);
        }
    } elseif ($do === 'restore' || $do === 'forget') {
        $n = 0;
        foreach ($ids as $id) {
            if ($do === 'forget') {
                $HC::forget((int)$id);
                $n++;
            } else {
                $why = $HC::restore((int)$id, $actor);
                $why === '' ? $n++ : $messageStack->add_session($why, 'warning');
            }
        }
        if ($do === 'forget' && $n) {
            $HC::log($actor, '', 'deleted', $n, 'Held items deleted for good.');
        }
        $messageStack->add_session($n . ($do === 'restore' ? ' restored.' : ' deleted for good.'), 'success');
    } elseif ($do === 'tasks') {
        foreach ($zhcTasks as $k => $t) {
            $code = 'ZENX_HC_' . $HC::code($k);
            if (isset($_POST['days'][$k])) {
                $HC::saveSetting($code . '_DAYS', (string)max((int)$t['min_days'], min(36500, (int)$_POST['days'][$k])));
            }
            $HC::saveSetting($code . '_AUTO', !empty($_POST['auto'][$k]) && $t['auto_ok'] ? '1' : '0');
        }
        $messageStack->add_session('Saved. Nothing was cleaned by saving.', 'success');
    } elseif ($do === 'settings') {
        foreach ($HC::SETTINGS as $k => $def) {
            $value = trim($zhcStr($_POST['set'][$k] ?? ''));
            if (in_array($k, ['ZENX_HC_CRON_ENABLED', 'ZENX_HC_EMAIL_ON', 'ZENX_HC_IMAGE_ROOT'], true)) {
                $value = $value === '1' ? '1' : '0';
            } elseif (ctype_digit($def[1])) {
                $value = (string)max(0, (int)$value);
            }
            $HC::saveSetting($k, $value);
        }
        $messageStack->add_session('Settings saved.', 'success');
    } elseif ($do === 'addrule') {
        $rule = [];
        foreach (['label', 'table_name', 'date_column', 'status_column', 'status_values', 'child_table', 'child_column'] as $f) {
            $rule[$f] = mb_substr(trim($zhcStr($_POST['rule'][$f] ?? '')), 0, $f === 'label' ? 80 : ($f === 'status_values' ? 255 : 64));
        }
        $rule['days'] = max(1, min(36500, (int)($_POST['rule']['days'] ?? 365)));
        if (DB_PREFIX !== '') {
            foreach (['table_name', 'child_table'] as $f) {
                if (str_starts_with($rule[$f], DB_PREFIX)) {
                    $rule[$f] = substr($rule[$f], strlen(DB_PREFIX));
                }
            }
        }
        if ($rule['label'] === '' || ZenxHouseCleaningTasks::fromRule($rule) === null) {
            $messageStack->add_session('Rule not added. Check the name, table and column names. Zen Cart\'s own tables and money records cannot be used.', 'error');
        } else {
            $db->Execute("INSERT INTO " . DB_PREFIX . "zenx_hc_rules (" . implode(', ', array_keys($rule)) . ") VALUES ('" . implode("', '", array_map('zen_db_input', $rule)) . "')");
            $messageStack->add_session('Rule added. It stays off until you review it or set it to Automatic.', 'success');
        }
    } elseif ($do === 'delrule') {
        $id = (int)($_POST['rule_id'] ?? 0);
        $db->Execute("DELETE FROM " . DB_PREFIX . "zenx_hc_rules WHERE rule_id = " . $id);
        $db->Execute("DELETE FROM " . TABLE_CONFIGURATION . " WHERE configuration_key IN ('ZENX_HC_RULE_" . $id . "_DAYS', 'ZENX_HC_RULE_" . $id . "_AUTO')");
    }
    zen_redirect($zhcUrl($back));
}
$zhcForm = static fn(string $q, string $do, string $task = '') => zen_draw_form('zhc_' . $do, FILENAME_ZENX_HOUSE_CLEANER, $q, 'post')
    . zen_draw_hidden_field('do', $do) . ($task !== '' ? zen_draw_hidden_field('task', $task) : '');
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zhc{padding:12px 22px 90px;max-width:1300px}
.zhc h2{font-size:19px;margin:24px 0 8px}
.zhc .muted{opacity:.7;font-size:12px}
.zhc input[type=number]{width:90px}
.zhc .table td{vertical-align:middle}
.zhc .bar{margin:12px 0}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zhc">
<h1>zenX House Cleaning</h1>
<ul class="nav nav-tabs">
<?php foreach ($zhcTabs as $k => $label) { ?>
  <li class="<?php echo $k === $zhcTab && $zhcReview === '' ? 'active' : ''; ?>"><a href="<?php echo $zhcUrl('tab=' . $k); ?>"><?php echo $label; ?></a></li>
<?php } ?>
</ul>

<?php if ($zhcReview !== '') {
    $task = $zhcTasks[$zhcReview];
    $size = $HC::num('ZENX_HC_PAGE_SIZE', 10, 500);
    $items = $HC::eligible($zhcReview, $size);
    $kept = $HC::kept($zhcReview);
?>
  <h2><?php echo $zhcE($task['label']); ?></h2>
  <p><?php echo $zhcE($task['help']); ?></p>
  <p><?php echo $HC::count($zhcReview); ?> ready to clean. Showing the first <?php echo count($items); ?>.
    <a href="<?php echo $zhcUrl(); ?>">Back to the list</a></p>
  <?php echo $zhcForm('task=' . $zhcReview, 'clean', $zhcReview); ?>
  <table class="table table-condensed table-striped">
    <tr><th><input type="checkbox" aria-label="Tick all" onclick="this.closest('table').querySelectorAll('[name=&quot;ids[]&quot;]').forEach(c=>c.checked=this.checked)"></th><th>Item</th></tr>
    <?php foreach ($items as $item) { ?>
      <tr><td><input type="checkbox" name="ids[]" value="<?php echo $zhcE($item['id']); ?>"></td><td><?php echo $zhcE($item['label']); ?></td></tr>
    <?php } ?>
    <?php if (!$items) { ?><tr><td colspan="2">Nothing to clean.</td></tr><?php } ?>
  </table>
  <div class="bar">
    <button class="btn btn-primary" onclick="this.form.elements['do'].value='clean';return confirm('Clean up the ticked items?')">Clean up ticked</button>
    <button class="btn btn-default" onclick="this.form.elements['do'].value='keep'">Always keep ticked</button>
  </div>
  </form>
  <?php if ($kept) { ?>
    <h2>Always kept</h2>
    <?php echo $zhcForm('task=' . $zhcReview, 'unkeep', $zhcReview); ?>
    <?php foreach ($kept as $id => $label) { ?><div><label><input type="checkbox" name="ids[]" value="<?php echo $zhcE($id); ?>"> <?php echo $zhcE($label); ?></label></div><?php } ?>
    <button class="btn btn-default">Stop keeping ticked</button>
    </form>
  <?php } ?>

<?php } elseif ($zhcTab === 'clean') { ?>
  <p>Press <strong>Review</strong> to see exactly what would go, then choose. Removed items can be brought back from the <strong>Restore</strong> tab.
     <strong>Automatic</strong> is off until you tick it, and only runs from the scheduled job.</p>
  <?php echo $zhcForm('tab=clean', 'tasks'); ?>
  <?php $group = null; $groups = [];
  foreach ($zhcTasks as $k => $t) { $groups[$t['group']][$k] = $t; }
  foreach ($groups as $group => $list) { ?>
    <h2><?php echo $zhcE($group); ?></h2>
    <table class="table table-striped">
      <tr><th style="width:52%">What</th><th>Older than (days)</th><th>Ready now</th><th>Automatic</th><th></th></tr>
      <?php foreach ($list as $k => $t) { $n = $HC::count($k); ?>
      <tr>
        <td><strong><?php echo $zhcE($t['label']); ?></strong><div class="muted"><?php echo $zhcE($t['help']); ?></div></td>
        <td><?php if ((int)$t['days'] > 0 || (int)$t['min_days'] > 0) { ?><input class="form-control" type="number" min="<?php echo (int)$t['min_days']; ?>" name="days[<?php echo $zhcE($k); ?>]" value="<?php echo $HC::days($k); ?>"><?php } else { ?>&ndash;<?php } ?></td>
        <td><?php echo $n; ?></td>
        <td><?php if ($t['auto_ok']) { ?><input type="checkbox" name="auto[<?php echo $zhcE($k); ?>]" value="1" <?php echo $HC::isAuto($k) ? 'checked' : ''; ?>><?php } else { ?><span class="muted">By hand</span><?php } ?></td>
        <td><?php if ($n) { ?><a class="btn btn-default btn-sm" href="<?php echo $zhcUrl('task=' . $k); ?>">Review</a><?php } ?></td>
      </tr>
      <?php } ?>
    </table>
  <?php } ?>
  <button class="btn btn-primary">Save days and Automatic</button>
  </form>

<?php } elseif ($zhcTab === 'held') {
    $days = $HC::num('ZENX_HC_HOLD_DAYS', 0, 3650);
    $q = mb_substr($zhcStr($_GET['q'] ?? ''), 0, 80);
    $held = $HC::rows("SELECT hold_id, task, label, held_at FROM " . DB_PREFIX . "zenx_hc_holding" . ($q !== '' ? " WHERE label LIKE '%" . zen_db_input($q) . "%'" : '') . " ORDER BY hold_id DESC LIMIT " . $HC::num('ZENX_HC_PAGE_SIZE', 10, 500));
?>
  <p><?php echo $days ? 'Removed items are kept ' . $days . ' days, then deleted for good by the scheduled job.' : 'Removed items are kept until you delete them.'; ?></p>
  <form method="get" action="<?php echo zen_href_link(FILENAME_ZENX_HOUSE_CLEANER); ?>">
    <input type="hidden" name="cmd" value="<?php echo FILENAME_ZENX_HOUSE_CLEANER; ?>"><input type="hidden" name="tab" value="held">
    <input name="q" value="<?php echo $zhcE($q); ?>" placeholder="Search"> <button class="btn btn-default btn-sm">Search</button>
  </form>
  <?php echo $zhcForm('tab=held', 'restore'); ?>
  <table class="table table-condensed table-striped">
    <tr><th></th><th>Removed</th><th>From</th><th>Item</th></tr>
    <?php foreach ($held as $h) { ?>
      <tr><td><input type="checkbox" name="ids[]" value="<?php echo (int)$h['hold_id']; ?>"></td><td><?php echo $zhcE($h['held_at']); ?></td>
        <td><?php echo $zhcE($zhcTasks[$h['task']]['label'] ?? $h['task']); ?></td><td><?php echo $zhcE($h['label']); ?></td></tr>
    <?php } ?>
    <?php if (!$held) { ?><tr><td colspan="4">Nothing is being held.</td></tr><?php } ?>
  </table>
  <button class="btn btn-primary" onclick="this.form.elements['do'].value='restore'">Restore ticked</button>
  <button class="btn btn-default" onclick="this.form.elements['do'].value='forget';return confirm('Delete the ticked items for good? This cannot be undone.')">Delete ticked for good</button>
  </form>
  <h2>Saved CSV files</h2>
  <?php $files = glob($HC::storeDir('exports') . '/*.csv') ?: []; rsort($files);
  foreach ($files as $f) { ?><div><a href="<?php echo $zhcUrl('csv=' . urlencode(basename($f))); ?>"><?php echo $zhcE(basename($f)); ?></a> <span class="muted"><?php echo $HC::bytes(filesize($f)); ?></span></div><?php }
  if (!$files) { ?><p>None yet.</p><?php } ?>

<?php } elseif ($zhcTab === 'health') { ?>
  <h2>Largest database tables</h2>
  <table class="table table-condensed table-striped"><tr><th>Table</th><th>Records (about)</th><th>Size</th></tr>
    <?php foreach ($HC::tableSizes() as $r) { ?><tr><td><?php echo $zhcE($r['name']); ?></td><td><?php echo number_format((float)$r['records']); ?></td><td><?php echo $HC::bytes($r['bytes']); ?></td></tr><?php } ?>
  </table>
  <h2>Folders</h2>
  <table class="table table-condensed table-striped"><tr><th>Folder</th><th>Size</th></tr>
    <?php foreach ($HC::folderSizes() as $name => $size) { ?><tr><td><?php echo $zhcE($name); ?></td><td><?php echo $HC::bytes($size); ?></td></tr><?php } ?>
  </table>

<?php } elseif ($zhcTab === 'rules') { ?>
  <p>Add cleanup for a table from any other module. Zen Cart's own tables and money records are refused. Back up your database before using a new rule.</p>
  <table class="table table-striped"><tr><th>Name</th><th>Table</th><th>Date column</th><th>Status filter</th><th></th></tr>
  <?php foreach ($HC::rows("SELECT * FROM " . DB_PREFIX . "zenx_hc_rules ORDER BY label") as $r) { ?>
    <tr><td><?php echo $zhcE($r['label']); ?><?php if (!isset($zhcTasks['rule_' . $r['rule_id']])) { ?> <span class="muted">(not active: the table or a column is missing)</span><?php } ?></td>
      <td><?php echo $zhcE($r['table_name']); ?></td><td><?php echo $zhcE($r['date_column']); ?></td><td><?php echo $zhcE(trim($r['status_column'] . ' ' . $r['status_values'])); ?></td>
      <td><?php echo $zhcForm('tab=rules', 'delrule') . zen_draw_hidden_field('rule_id', $r['rule_id']); ?><button class="btn btn-default btn-sm" onclick="return confirm('Remove this rule?')">Remove</button></form></td></tr>
  <?php } ?>
  </table>
  <h2>New rule</h2>
  <?php echo $zhcForm('tab=rules', 'addrule'); ?>
  <?php foreach (['label' => ['Name', 'Old support tickets'], 'table_name' => ['Table', 'my_module_tickets'], 'date_column' => ['Date column used for age', 'date_added'],
      'days' => ['Older than (days)', '365'], 'status_column' => ['Status column (optional)', 'status'], 'status_values' => ['Only these statuses (commas)', 'closed,cancelled'],
      'child_table' => ['Related table (optional)', 'my_module_ticket_notes'], 'child_column' => ['Column there holding the record number', 'ticket_id']] as $f => [$label, $hint]) { ?>
    <div class="form-group"><label><?php echo $label; ?></label> <input class="form-control" style="max-width:420px" name="rule[<?php echo $f; ?>]" placeholder="<?php echo $hint; ?>"></div>
  <?php } ?>
  <button class="btn btn-primary">Add rule</button>
  </form>

<?php } elseif ($zhcTab === 'settings') { ?>
  <?php echo $zhcForm('tab=settings', 'settings'); ?>
  <?php foreach ($HC::SETTINGS as $k => [$title, $default, $help]) { $v = $HC::setting($k); ?>
    <div class="form-group"><label><?php echo $zhcE($title); ?></label>
      <?php if (in_array($k, ['ZENX_HC_CRON_ENABLED', 'ZENX_HC_EMAIL_ON', 'ZENX_HC_IMAGE_ROOT'], true)) { ?>
        <select class="form-control" style="max-width:120px" name="set[<?php echo $k; ?>]"><option value="0">No</option><option value="1" <?php echo $v === '1' ? 'selected' : ''; ?>>Yes</option></select>
      <?php } else { ?>
        <input class="form-control" style="max-width:560px" name="set[<?php echo $k; ?>]" value="<?php echo $zhcE($v); ?>">
      <?php } ?>
      <div class="muted"><?php echo $zhcE($help); ?></div></div>
  <?php } ?>
  <button class="btn btn-primary">Save settings</button>
  </form>
  <h2>Scheduled job</h2>
  <p>Ask your host to run this once a day:</p>
  <pre>php <?php echo $zhcE(dirname(__DIR__) . '/cron/zenx_house_cleaning_cron.php'); ?> --run</pre>

<?php } else { ?>
  <table class="table table-condensed table-striped"><tr><th>When</th><th>Who</th><th>What</th><th>Action</th><th>Count</th><th>Note</th></tr>
  <?php foreach ($HC::rows("SELECT * FROM " . DB_PREFIX . "zenx_hc_log ORDER BY log_id DESC LIMIT 200") as $r) { ?>
    <tr><td><?php echo $zhcE($r['run_at']); ?></td><td><?php echo $zhcE($r['actor']); ?></td><td><?php echo $zhcE($zhcTasks[$r['task']]['label'] ?? $r['task']); ?></td>
      <td><?php echo $zhcE($r['action']); ?></td><td><?php echo (int)$r['record_count']; ?></td><td><?php echo $zhcE($r['detail']); ?></td></tr>
  <?php } ?>
  </table>
<?php } ?>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>

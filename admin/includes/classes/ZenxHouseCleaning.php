<?php
/**
 * zenX House Cleaning - engine. Copy first, then delete: a copy goes to
 * the holding area (restorable), except data the store rebuilds itself
 * and the admin activity log, which is written to a CSV file.
 *
 * @license GNU General Public License v2.0
 */
if (!defined('TABLE_CONFIGURATION')) { die('Illegal Access'); }

require_once __DIR__ . '/ZenxHouseCleaningTasks.php';

class ZenxHouseCleaning
{
    /** key => [title, default, help] */
    public const SETTINGS = [
        'ZENX_HC_CRON_ENABLED' => ['Scheduled cleaning on', '0', 'The scheduled job cleans only what is ticked Automatic.'],
        'ZENX_HC_HOLD_DAYS' => ['Days to keep removed items for Restore', '30', '0 keeps them until you delete them.'],
        'ZENX_HC_BATCH_LIMIT' => ['Most records per task per run', '500', ''],
        'ZENX_HC_PAGE_SIZE' => ['Items shown on Review and Restore', '50', ''],
        'ZENX_HC_LOG_DAYS' => ['Days to keep the House Cleaning history', '730', ''],
        'ZENX_HC_EMAIL_ON' => ['Email a summary after scheduled runs', '0', ''],
        'ZENX_HC_EMAIL_TO' => ['Summary email address', '', 'Blank sends to the store owner.'],
        'ZENX_HC_IMAGE_SKIP' => ['Image folders never checked', 'banners,uploads,icons,template_icons,payment,small', 'Folder names inside images/, separated by commas.'],
        'ZENX_HC_IMAGE_ROOT' => ['Also check the top images folder', '0', 'Site graphics often live there, so review carefully.'],
    ];

    private static ?array $tasks = null;
    private static array $columns = [];

    public static function tableExists(string $table): bool
    {
        return self::columns($table) !== [];
    }

    /** column => true when part of the primary key; [] when no table. */
    public static function columns(string $table): array
    {
        if (!isset(self::$columns[$table])) {
            $out = [];
            foreach (self::rows("SELECT COLUMN_NAME AS c, COLUMN_KEY AS k FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
                . zen_db_input($table) . "' ORDER BY ORDINAL_POSITION") as $r) {
                $out[(string)$r['c']] = $r['k'] === 'PRI';
            }
            self::$columns[$table] = $out;
        }
        return self::$columns[$table];
    }

    public static function rows(string $sql): array
    {
        global $db;
        $out = [];
        $r = $db->Execute($sql);
        while (!$r->EOF) {
            $out[] = $r->fields;
            $r->MoveNext();
        }
        return $out;
    }

    /** A write without Zen Cart's fatal error page; true on success. */
    private static function quietly(string $sql): bool
    {
        global $db;
        $was = $db->dieOnErrors;
        $db->dieOnErrors = false;
        $db->error_number = 0;
        try {
            $db->Execute($sql);
            $ok = (int)$db->error_number === 0;
        } catch (Throwable $e) {
            $ok = false;
        }
        $db->dieOnErrors = $was;
        return $ok;
    }

    public static function setting(string $key): string
    {
        $r = self::rows("SELECT configuration_value AS v FROM " . TABLE_CONFIGURATION . " WHERE configuration_key = '" . zen_db_input($key) . "' LIMIT 1");
        return $r ? (string)$r[0]['v'] : (string)(self::SETTINGS[$key][1] ?? '');
    }

    public static function saveSetting(string $key, string $value): void
    {
        global $db;
        if (self::rows("SELECT 1 AS x FROM " . TABLE_CONFIGURATION . " WHERE configuration_key = '" . zen_db_input($key) . "'")) {
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . zen_db_input($value) . "', last_modified = now() WHERE configuration_key = '" . zen_db_input($key) . "'");
            return;
        }
        // Group 6 is Zen Cart's hidden module-settings group.
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, date_added) VALUES ('"
            . zen_db_input(self::SETTINGS[$key][0] ?? $key) . "', '" . zen_db_input($key) . "', '" . zen_db_input($value) . "', 'Set in Tools > zenX House Cleaning.', 6, 0, now())");
    }

    public static function num(string $key, int $min, int $max): int
    {
        return max($min, min($max, (int)self::setting($key)));
    }

    public static function ensureSchema(): void
    {
        global $db;
        $p = DB_PREFIX;
        $db->Execute("CREATE TABLE IF NOT EXISTS {$p}zenx_hc_holding (hold_id INT UNSIGNED NOT NULL AUTO_INCREMENT, task VARCHAR(40) NOT NULL, kind VARCHAR(8) NOT NULL,
            label VARCHAR(255) NOT NULL DEFAULT '', payload LONGTEXT NOT NULL, held_at DATETIME NOT NULL, actor VARCHAR(64) NOT NULL DEFAULT '', PRIMARY KEY (hold_id), KEY idx_held (held_at))");
        $db->Execute("CREATE TABLE IF NOT EXISTS {$p}zenx_hc_keep (task VARCHAR(40) NOT NULL, key_hash CHAR(32) NOT NULL, label VARCHAR(255) NOT NULL DEFAULT '', PRIMARY KEY (task, key_hash))");
        $db->Execute("CREATE TABLE IF NOT EXISTS {$p}zenx_hc_log (log_id INT UNSIGNED NOT NULL AUTO_INCREMENT, run_at DATETIME NOT NULL, actor VARCHAR(64) NOT NULL DEFAULT '',
            task VARCHAR(40) NOT NULL DEFAULT '', action VARCHAR(24) NOT NULL, record_count INT NOT NULL DEFAULT 0, detail VARCHAR(255) NOT NULL DEFAULT '', PRIMARY KEY (log_id), KEY idx_run (run_at))");
        $db->Execute("CREATE TABLE IF NOT EXISTS {$p}zenx_hc_rules (rule_id INT UNSIGNED NOT NULL AUTO_INCREMENT, label VARCHAR(80) NOT NULL, table_name VARCHAR(64) NOT NULL,
            date_column VARCHAR(64) NOT NULL, days INT NOT NULL DEFAULT 365, status_column VARCHAR(64) NOT NULL DEFAULT '', status_values VARCHAR(255) NOT NULL DEFAULT '',
            child_table VARCHAR(64) NOT NULL DEFAULT '', child_column VARCHAR(64) NOT NULL DEFAULT '', PRIMARY KEY (rule_id))");
    }

    public static function log(string $actor, string $task, string $action, int $count, string $detail = ''): void
    {
        global $db;
        $db->Execute("INSERT INTO " . DB_PREFIX . "zenx_hc_log (run_at, actor, task, action, record_count, detail) VALUES (now(), '" . zen_db_input(mb_substr($actor, 0, 64)) . "', '"
            . zen_db_input($task) . "', '" . zen_db_input($action) . "', " . $count . ", '" . zen_db_input(mb_substr($detail, 0, 255)) . "')");
    }

    // ---- tasks ---------------------------------------------------

    /** Every task whose tables exist on this store. */
    public static function tasks(): array
    {
        if (self::$tasks === null) {
            self::$tasks = array_filter(ZenxHouseCleaningTasks::all(), [self::class, 'usable']);
        }
        return self::$tasks;
    }

    private static function usable(array $task): bool
    {
        if ($task['type'] !== 'rows') {
            return true;
        }
        $cols = self::columns(DB_PREFIX . $task['table']);
        if (array_diff(array_merge($task['key'], $task['needs']), array_keys($cols)) !== []) {
            return false;
        }
        foreach ($task['children'] as [$table, $map]) {
            $child = self::columns(DB_PREFIX . $table);
            if ($child !== [] && array_diff(array_keys($map), array_keys($child)) !== []) {
                return false;
            }
        }
        return true;
    }

    public static function code(string $key): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', $key));
    }

    public static function days(string $key): int
    {
        $task = self::tasks()[$key];
        $stored = self::setting('ZENX_HC_' . self::code($key) . '_DAYS');
        return max((int)$task['min_days'], min(36500, $stored === '' ? (int)$task['days'] : (int)$stored));
    }

    public static function isAuto(string $key): bool
    {
        return !empty(self::tasks()[$key]['auto_ok']) && self::setting('ZENX_HC_' . self::code($key) . '_AUTO') === '1';
    }

    private static function where(array $task, int $days): string
    {
        $where = is_callable($task['where']) ? (string)($task['where'])($days) : (string)$task['where'];
        $where = str_replace(['{days}', '{p}', '{t}'], [(string)$days, DB_PREFIX, DB_PREFIX . $task['table']], $where);
        return $where === '' ? '1=0' : '(' . $where . ')';
    }

    public static function kept(string $key): array
    {
        $out = [];
        foreach (self::rows("SELECT key_hash, label FROM " . DB_PREFIX . "zenx_hc_keep WHERE task = '" . zen_db_input($key) . "'") as $r) {
            $out[$r['key_hash']] = $r['label'];
        }
        return $out;
    }

    /** What would be cleaned now, leaving out kept items. */
    public static function eligible(string $key, int $limit): array
    {
        $task = self::tasks()[$key] ?? null;
        if ($task === null) {
            return [];
        }
        $kept = self::kept($key);
        $out = [];
        if ($task['type'] === 'files') {
            foreach (($task['list'])(self::days($key)) as $path => $label) {
                if (!isset($kept[md5($path)]) && count($out) < $limit) {
                    $out[] = ['id' => md5($path), 'label' => $label, 'key' => $path];
                }
            }
            return $out;
        }
        $keys = implode(', ', $task['key']);
        $label = str_replace('{p}', DB_PREFIX, $task['label_sql'] !== '' ? $task['label_sql'] : "''");
        foreach (self::rows("SELECT " . $keys . ", (" . $label . ") AS zhc_label FROM " . DB_PREFIX . $task['table']
            . " WHERE " . self::where($task, self::days($key)) . " ORDER BY " . $keys . " LIMIT " . ($limit + count($kept))) as $row) {
            $values = array_map(static fn($c) => (string)$row[$c], $task['key']);
            $id = md5(json_encode($values, JSON_INVALID_UTF8_SUBSTITUTE));
            if (!isset($kept[$id]) && count($out) < $limit) {
                $text = trim((string)$row['zhc_label']);
                // Never print a session key.
                $name = $key === 'sessions' ? 'Session' : '#' . implode('/', $values);
                $out[] = ['id' => $id, 'label' => $name . ($text === '' ? '' : ' - ' . mb_substr($text, 0, 160)), 'key' => $values];
            }
        }
        return $out;
    }

    public static function count(string $key): int
    {
        $task = self::tasks()[$key];
        if ($task['type'] === 'files') {
            return count(self::eligible($key, PHP_INT_MAX));
        }
        $r = self::rows("SELECT COUNT(*) AS c FROM " . DB_PREFIX . $task['table'] . " WHERE " . self::where($task, self::days($key)));
        return max(0, (int)$r[0]['c'] - count(self::kept($key)));
    }

    public static function keep(string $key, array $item): void
    {
        global $db;
        $db->Execute("REPLACE INTO " . DB_PREFIX . "zenx_hc_keep (task, key_hash, label) VALUES ('" . zen_db_input($key) . "', '" . zen_db_input($item['id']) . "', '" . zen_db_input(mb_substr($item['label'], 0, 255)) . "')");
    }

    public static function unkeep(string $key, string $id): void
    {
        global $db;
        $db->Execute("DELETE FROM " . DB_PREFIX . "zenx_hc_keep WHERE task = '" . zen_db_input($key) . "' AND key_hash = '" . zen_db_input($id) . "'");
    }

    // ---- cleaning ----------------------------------------------

    /** Clean eligible items; $only limits it to ticked ids. */
    public static function clean(string $key, string $actor, ?array $only = null): array
    {
        $task = self::tasks()[$key] ?? null;
        $result = ['done' => 0, 'failed' => 0];
        if ($task === null) {
            return $result;
        }
        $limit = self::num('ZENX_HC_BATCH_LIMIT', 1, 5000);
        $items = self::eligible($key, $only === null ? $limit : 100000);
        if ($only !== null) {
            $want = array_flip($only);
            $items = array_slice(array_values(array_filter($items, static fn($i) => isset($want[$i['id']]))), 0, $limit);
        }
        if ($items === []) {
            return $result;
        }
        if ($task['copy'] === 'csv') {
            $result = self::exportThenDelete($key, $task, $items);
        } else {
            foreach ($items as $item) {
                self::cleanOne($key, $task, $item, $actor) ? $result['done']++ : $result['failed']++;
            }
        }
        self::log($actor, $key, 'cleaned', $result['done'], $result['failed'] ? $result['failed'] . ' left alone (changed, or no copy could be made).' : '');
        return $result;
    }

    private static function cleanOne(string $key, array $task, array $item, string $actor): bool
    {
        global $db;
        if ($task['type'] === 'files') {
            return self::holdFile($key, $item, $actor);
        }
        $table = DB_PREFIX . $task['table'];
        $parts = [];
        foreach ($task['key'] as $i => $col) {
            $parts[] = $col . " = '" . zen_db_input($item['key'][$i]) . "'";
        }
        $match = implode(' AND ', $parts) . ' AND ' . self::where($task, self::days($key));
        $found = self::rows("SELECT * FROM " . $table . " WHERE " . $match);
        if (count($found) !== 1) {
            return false;
        }
        $children = [];
        foreach ($task['children'] as [$childTable, $map]) {
            if (!self::tableExists(DB_PREFIX . $childTable)) {
                continue;
            }
            $on = [];
            foreach ($map as $childCol => $parentCol) {
                $on[] = $childCol . " = '" . zen_db_input((string)$found[0][$parentCol]) . "'";
            }
            $on = implode(' AND ', $on);
            $children[] = ['table' => $childTable, 'where' => $on, 'rows' => self::rows("SELECT * FROM " . DB_PREFIX . $childTable . " WHERE " . $on)];
        }
        $holdId = 0;
        if ($task['copy'] === 'hold') {
            $data = [['table' => $task['table'], 'rows' => $found]];
            foreach ($children as $c) {
                $data[] = ['table' => $c['table'], 'rows' => $c['rows']];
            }
            $holdId = self::hold($key, 'rows', $item['label'], $data, $actor);
            if ($holdId === 0) {
                return false; // no copy, no delete
            }
        }
        // Parent first, re-testing eligibility: a record that changed since
        // it was listed stays, and so does everything attached to it.
        if (!self::quietly("DELETE FROM " . $table . " WHERE " . $match) || $db->affectedRows() < 1) {
            self::discard($holdId);
            return false;
        }
        foreach ($children as $c) {
            self::quietly("DELETE FROM " . DB_PREFIX . $c['table'] . " WHERE " . $c['where']);
        }
        return true;
    }

    private static function exportThenDelete(string $key, array $task, array $items): array
    {
        global $db;
        $result = ['done' => 0, 'failed' => count($items)];
        $dir = self::storeDir('exports');
        $col = $task['key'][0];
        $ids = implode(',', array_map(static fn($i) => "'" . zen_db_input($i['key'][0]) . "'", $items));
        $match = $col . ' IN (' . $ids . ') AND ' . self::where($task, self::days($key));
        $rows = self::rows("SELECT * FROM " . DB_PREFIX . $task['table'] . " WHERE " . $match . " ORDER BY " . $col);
        if ($dir === '' || $rows === []) {
            return $result;
        }
        $out = @fopen($dir . '/' . $key . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.csv', 'x');
        if ($out === false) {
            return $result;
        }
        $ok = fputcsv($out, array_keys($rows[0]), ',', '"', '') !== false;
        foreach ($rows as $row) {
            if (!empty($row['gzpost'])) {
                $plain = @gzinflate((string)$row['gzpost']);
                $row['gzpost'] = $plain === false ? base64_encode((string)$row['gzpost']) : $plain;
            }
            $ok = $ok && fputcsv($out, array_map([self::class, 'csvSafe'], $row), ',', '"', '') !== false;
        }
        $ok = fclose($out) && $ok;
        // Delete exactly the rows that were written.
        $written = implode(',', array_map(static fn($r) => "'" . zen_db_input((string)$r[$col]) . "'", $rows));
        if (!$ok || !self::quietly("DELETE FROM " . DB_PREFIX . $task['table'] . " WHERE " . $col . " IN (" . $written . ")")) {
            return $result;
        }
        $done = (int)$db->affectedRows();
        return ['done' => $done, 'failed' => max(0, count($items) - $done)];
    }

    /** Stop spreadsheet programs running a value as a formula. */
    public static function csvSafe($value): string
    {
        $value = (string)$value;
        return $value !== '' && !is_numeric($value) && strpbrk($value[0], "=+-@\t\r") !== false ? "'" . $value : $value;
    }

    // ---- holding area ------------------------------------------

    /** Private folder under the store's logs folder, or ''. */
    public static function storeDir(string $sub): string
    {
        $base = (defined('DIR_FS_LOGS') ? rtrim(DIR_FS_LOGS, '/') : DIR_FS_CATALOG . 'logs') . '/zenx_house_cleaning';
        $dir = $base . '/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return '';
        }
        if (!is_file($base . '/.htaccess')) {
            @file_put_contents($base . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        }
        return $dir;
    }

    private static function hold(string $task, string $kind, string $label, array $data, string $actor): int
    {
        global $db;
        $ok = self::quietly("INSERT INTO " . DB_PREFIX . "zenx_hc_holding (task, kind, label, payload, held_at, actor) VALUES ('" . zen_db_input($task) . "', '" . $kind . "', '"
            . zen_db_input(mb_substr($label, 0, 255)) . "', '" . base64_encode(serialize($data)) . "', now(), '" . zen_db_input(mb_substr($actor, 0, 64)) . "')");
        return $ok ? (int)$db->insert_ID() : 0;
    }

    private static function discard(int $holdId): void
    {
        global $db;
        $db->Execute("DELETE FROM " . DB_PREFIX . "zenx_hc_holding WHERE hold_id = " . $holdId);
    }

    private static function holdFile(string $task, array $item, string $actor): bool
    {
        $from = $item['key'];
        $root = rtrim(DIR_FS_CATALOG, '/') . '/';
        $dir = self::storeDir('files');
        if ($dir === '' || !str_starts_with($from, $root) || str_contains($from, '/../') || !file_exists($from) || is_link($from)) {
            return false;
        }
        $name = date('Ymd') . '-' . bin2hex(random_bytes(6));
        $holdId = self::hold($task, 'file', $item['label'], ['from' => substr($from, strlen($root)), 'to' => $name], $actor);
        if ($holdId === 0) {
            return false;
        }
        if (!@rename($from, $dir . '/' . $name)) {
            self::discard($holdId);
            return false;
        }
        return true;
    }

    private static function held(int $holdId): ?array
    {
        $r = self::rows("SELECT * FROM " . DB_PREFIX . "zenx_hc_holding WHERE hold_id = " . $holdId);
        $data = $r ? unserialize((string)base64_decode((string)$r[0]['payload']), ['allowed_classes' => false]) : false;
        return is_array($data) ? $r[0] + ['data' => $data] : null;
    }

    private static function literal($value): string
    {
        return $value === null ? 'NULL' : "_binary X'" . bin2hex((string)$value) . "'";
    }

    /** Put a held item back. '' on success, otherwise the reason. */
    public static function restore(int $holdId, string $actor): string
    {
        $held = self::held($holdId);
        if ($held === null) {
            return 'That item is no longer being held.';
        }
        if ($held['kind'] === 'file') {
            $to = rtrim(DIR_FS_CATALOG, '/') . '/' . $held['data']['from'];
            $from = self::storeDir('files') . '/' . basename($held['data']['to']);
            if (file_exists($to)) {
                return 'Something is already at ' . $held['data']['from'] . '.';
            }
            if (!is_dir(dirname($to))) {
                @mkdir(dirname($to), 0755, true);
            }
            if (!file_exists($from) || !@rename($from, $to)) {
                return 'The file could not be moved back. Check folder permissions.';
            }
        } else {
            // Check everything first so a refusal changes nothing.
            $first = true;
            foreach ($held['data'] as $set) {
                $primary = array_keys(array_filter(self::columns(DB_PREFIX . $set['table'])));
                if ($set['rows'] && !self::tableExists(DB_PREFIX . $set['table'])) {
                    return 'The table ' . $set['table'] . ' no longer exists.';
                }
                foreach ($set['rows'] as $i => $row) {
                    $match = array_map(static fn($c) => $c . ' = ' . self::literal($row[$c] ?? null), $primary);
                    if ($match && self::rows("SELECT 1 AS x FROM " . DB_PREFIX . $set['table'] . " WHERE " . implode(' AND ', $match))) {
                        if ($first) {
                            return 'A record with the same number is already in ' . $set['table'] . '.';
                        }
                    }
                }
                $first = false;
            }
            foreach ($held['data'] as $n => $set) {
                $cols = self::columns(DB_PREFIX . $set['table']);
                foreach ($set['rows'] as $row) {
                    $row = array_intersect_key($row, $cols);
                    // The record itself must go in; IGNORE only for attached rows still there.
                    if (!self::quietly(($n === 0 ? "INSERT" : "INSERT IGNORE") . " INTO " . DB_PREFIX . $set['table'] . " (`" . implode('`, `', array_keys($row)) . "`) VALUES (" . implode(', ', array_map([self::class, 'literal'], $row)) . ")")) {
                        return 'The database would not take the record back into ' . $set['table'] . '. It is still being held.';
                    }
                }
            }
        }
        self::log($actor, $held['task'], 'restored', 1, $held['label']);
        self::discard($holdId);
        return '';
    }

    /** Delete one held item for good. */
    public static function forget(int $holdId): void
    {
        $held = self::held($holdId);
        if ($held !== null && $held['kind'] === 'file') {
            self::removePath(self::storeDir('files') . '/' . basename($held['data']['to']));
        }
        self::discard($holdId);
    }

    private static function removePath(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
        } elseif (is_dir($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $name) {
                self::removePath($path . '/' . $name);
            }
            @rmdir($path);
        }
    }

    /** Drop held items past their keep time, and old history. */
    public static function expire(string $actor): int
    {
        global $db;
        $days = self::num('ZENX_HC_HOLD_DAYS', 0, 3650);
        $n = 0;
        if ($days > 0) {
            foreach (self::rows("SELECT hold_id FROM " . DB_PREFIX . "zenx_hc_holding WHERE held_at < DATE_SUB(now(), INTERVAL " . $days . " DAY) LIMIT 2000") as $r) {
                self::forget((int)$r['hold_id']);
                $n++;
            }
        }
        $db->Execute("DELETE FROM " . DB_PREFIX . "zenx_hc_log WHERE run_at < DATE_SUB(now(), INTERVAL " . self::num('ZENX_HC_LOG_DAYS', 30, 3650) . " DAY)");
        if ($n > 0) {
            self::log($actor, '', 'expired', $n, 'Held longer than ' . $days . ' days, deleted for good.');
        }
        return $n;
    }

    public static function runAutomatic(string $actor): array
    {
        $lines = [];
        foreach (self::tasks() as $key => $task) {
            if (self::isAuto($key)) {
                $r = self::clean($key, $actor);
                if ($r['done'] || $r['failed']) {
                    $lines[] = $task['label'] . ': ' . $r['done'] . ' cleaned' . ($r['failed'] ? ', ' . $r['failed'] . ' left alone' : '');
                }
            }
        }
        $n = self::expire($actor);
        if ($n > 0) {
            $lines[] = 'Restore area: ' . $n . ' old items deleted for good';
        }
        return $lines;
    }

    // ---- health report -----------------------------------------

    public static function tableSizes(int $limit = 15): array
    {
        return self::rows("SELECT TABLE_NAME AS name, TABLE_ROWS AS records, (DATA_LENGTH + INDEX_LENGTH) AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY bytes DESC LIMIT " . $limit);
    }

    public static function folderSizes(): array
    {
        $out = [];
        foreach (['images', 'logs', 'cache', 'zc_plugins', 'download', 'pub'] as $name) {
            if (!is_dir(DIR_FS_CATALOG . $name)) {
                continue;
            }
            $bytes = 0;
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(DIR_FS_CATALOG . $name, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($it as $f) {
                if ($f->isFile()) {
                    $bytes += $f->getSize();
                }
            }
            $out[$name] = $bytes;
        }
        arsort($out);
        return $out;
    }

    public static function bytes($n): string
    {
        $n = (float)$n;
        foreach (['B', 'KB', 'MB'] as $unit) {
            if ($n < 1024) {
                return ($unit === 'B' ? (int)$n : number_format($n, 1)) . ' ' . $unit;
            }
            $n /= 1024;
        }
        return number_format($n, 1) . ' GB';
    }
}

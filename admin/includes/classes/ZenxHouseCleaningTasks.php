<?php
/**
 * zenX House Cleaning - what can be cleaned: store tasks, zenX modules
 * (shown when installed), other plugins and the owner's own rules.
 * In "where" text: {days} = age setting, {p} = table prefix, {t} = table.
 *
 * @license GNU General Public License v2.0
 */
if (!defined('TABLE_CONFIGURATION')) { die('Illegal Access'); }

class ZenxHouseCleaningTasks
{
    private const DEFAULTS = [
        'group' => 'Your own modules', 'label' => '', 'help' => '', 'type' => 'rows', 'table' => '', 'key' => [], 'where' => '',
        'needs' => [], 'children' => [], 'label_sql' => '', 'days' => 365, 'min_days' => 1, 'auto_ok' => true, 'copy' => 'hold', 'list' => null,
    ];

    public static function all(): array
    {
        $tasks = self::store() + self::leftovers() + self::files() + self::zenx() + self::providers() + self::ownRules();
        return array_map(static fn($t) => $t + self::DEFAULTS, $tasks);
    }

    private static function store(): array
    {
        $g = 'Store clutter';
        $ended = "status = 0 AND expires_date > '0001-01-01' AND expires_date < DATE_SUB(CURDATE(), INTERVAL {days} DAY)";
        return [
            'sessions' => ['group' => $g, 'label' => 'Expired sessions', 'table' => 'sessions', 'key' => ['sesskey'], 'days' => 2, 'copy' => 'none',
                'where' => 'expiry < UNIX_TIMESTAMP() - {days} * 86400', 'needs' => ['expiry'], 'label_sql' => 'FROM_UNIXTIME(expiry)',
                'help' => 'Sign-in sessions that have already run out. Cannot be restored.'],
            'dbcache' => ['group' => $g, 'label' => 'Database cache', 'table' => 'db_cache', 'key' => ['cache_entry_name'], 'days' => 7, 'copy' => 'none',
                'where' => 'cache_entry_created < UNIX_TIMESTAMP() - {days} * 86400', 'needs' => ['cache_entry_created'],
                'help' => 'The store rebuilds this itself. Cannot be restored.'],
            'baskets' => ['group' => $g, 'label' => 'Old saved baskets', 'table' => 'customers_basket', 'key' => ['customers_basket_id'], 'days' => 180,
                'where' => "customers_basket_date_added < DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL {days} DAY), '%Y%m%d')", 'needs' => ['customers_basket_date_added'],
                'label_sql' => "CONCAT('customer ', customers_id, ', product ', products_id, ', added ', customers_basket_date_added)",
                'children' => [['customers_basket_attributes', ['customers_id' => 'customers_id', 'products_id' => 'products_id']]],
                'help' => 'Items left in the carts of signed-in customers.'],
            'emails' => ['group' => $g, 'label' => 'Saved email archive', 'table' => 'email_archive', 'key' => ['archive_id'],
                'where' => 'date_sent < DATE_SUB(NOW(), INTERVAL {days} DAY)', 'needs' => ['date_sent'],
                'label_sql' => "CONCAT_WS(' ', date_sent, email_to_address, email_subject)", 'help' => 'Copies of sent email, when email archiving is on.'],
            'adminlog' => ['group' => $g, 'label' => 'Admin activity log', 'table' => 'admin_activity_log', 'key' => ['log_id'], 'days' => 55, 'copy' => 'csv',
                'where' => 'access_date < DATE_SUB(NOW(), INTERVAL {days} DAY)', 'needs' => ['access_date'], 'label_sql' => "CONCAT_WS(' ', access_date, page_accessed)",
                'help' => 'Saved to a CSV file, then removed from the log. Zen Cart warns once entries pass 60 days. PCI asks you to keep this history 12 months, so keep the files.'],
            'banners' => ['group' => $g, 'label' => 'Banner view history', 'table' => 'banners_history', 'key' => ['banners_history_id'],
                'where' => 'banners_history_date < DATE_SUB(NOW(), INTERVAL {days} DAY)', 'needs' => ['banners_history_date'], 'label_sql' => 'banners_history_date'],
            'specials' => ['group' => $g, 'label' => 'Expired specials', 'table' => 'specials', 'key' => ['specials_id'], 'days' => 180,
                'where' => $ended, 'needs' => ['status', 'expires_date'], 'label_sql' => "CONCAT('product ', products_id, ', ended ', expires_date)"],
            'featured' => ['group' => $g, 'label' => 'Expired featured products', 'table' => 'featured', 'key' => ['featured_id'], 'days' => 180,
                'where' => $ended, 'needs' => ['status', 'expires_date'], 'label_sql' => "CONCAT('product ', products_id, ', ended ', expires_date)"],
            'accounts' => ['group' => $g, 'label' => 'Accounts that never ordered', 'table' => 'customers', 'key' => ['customers_id'], 'days' => 730, 'min_days' => 30,
                'auto_ok' => false, 'where' => static fn(int $days): string => self::idleAccounts(), 'needs' => ['customers_email_address'],
                'label_sql' => "CONCAT_WS(' ', customers_firstname, customers_lastname, customers_email_address)",
                'children' => [['address_book', ['customers_id' => 'customers_id']], ['customers_info', ['customers_info_id' => 'customers_id']],
                    ['customers_basket', ['customers_id' => 'customers_id']], ['customers_basket_attributes', ['customers_id' => 'customers_id']]],
                'help' => 'No orders, reviews or store balance, and signed in no more than once. By hand only.'],
        ];
    }

    private static function idleAccounts(): string
    {
        $where = 'NOT EXISTS (SELECT 1 FROM {p}orders o WHERE o.customers_id = {t}.customers_id)'
            . ' AND EXISTS (SELECT 1 FROM {p}customers_info i WHERE i.customers_info_id = {t}.customers_id'
            . ' AND i.customers_info_date_account_created < DATE_SUB(NOW(), INTERVAL {days} DAY)'
            . ' AND COALESCE(i.customers_info_number_of_logons, 0) <= 1)';
        $cols = ZenxHouseCleaning::columns(DB_PREFIX . 'customers');
        foreach (['customers_group_pricing', 'customers_whole'] as $c) {
            if (isset($cols[$c])) {
                $where .= ' AND COALESCE({t}.' . $c . ', 0) = 0';
            }
        }
        // Any other table that mentions the customer keeps the account.
        foreach (ZenxHouseCleaning::rows("SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME IN ('customers_id', 'customer_id')") as $r) {
            $table = (string)$r['t'];
            if (DB_PREFIX !== '' && !str_starts_with($table, DB_PREFIX)) {
                continue;
            }
            $short = substr($table, strlen(DB_PREFIX));
            if (in_array($short, ['customers', 'address_book', 'customers_basket', 'customers_basket_attributes', 'whos_online'], true)) {
                continue;
            }
            $where .= ' AND NOT EXISTS (SELECT 1 FROM ' . $table . ' x WHERE x.' . $r['c'] . ' = {t}.customers_id)';
        }
        return $where;
    }

    private static function leftovers(): array
    {
        $make = static fn(string $label, string $table, array $key, array $children = []) => [
            'group' => 'Leftovers from deleted products', 'label' => $label, 'table' => $table, 'key' => $key, 'children' => $children,
            'where' => 'products_id > 0 AND NOT EXISTS (SELECT 1 FROM {p}products p WHERE p.products_id = {t}.products_id)',
            'needs' => ['products_id'], 'days' => 0, 'min_days' => 0, 'label_sql' => "CONCAT('deleted product ', products_id)",
        ];
        return [
            'left_attributes' => $make('Attributes', 'products_attributes', ['products_attributes_id'], [['products_attributes_download', ['products_attributes_id' => 'products_attributes_id']]]),
            'left_descriptions' => $make('Descriptions', 'products_description', ['products_id', 'language_id']),
            'left_categories' => $make('Category links', 'products_to_categories', ['products_id', 'categories_id']),
            'left_reviews' => $make('Reviews', 'reviews', ['reviews_id'], [['reviews_description', ['reviews_id' => 'reviews_id']]]),
            'left_specials' => $make('Specials', 'specials', ['specials_id']),
            'left_featured' => $make('Featured entries', 'featured', ['featured_id']),
        ];
    }

    private static function files(): array
    {
        $g = 'Files';
        return [
            'logs' => ['group' => $g, 'label' => 'Old log files', 'type' => 'files', 'days' => 30, 'help' => 'Debug logs in the logs folder.',
                'list' => static fn(int $days): array => self::oldLogs($days)],
            'images' => ['group' => $g, 'label' => 'Images nothing seems to use', 'type' => 'files', 'days' => 30, 'auto_ok' => false,
                'list' => static fn(int $days): array => self::unusedImages($days),
                'help' => 'Checked against products, categories, brands, banners and page text. A template can use a picture in ways this cannot see, so look before cleaning. By hand only.'],
            'plugins' => ['group' => $g, 'label' => 'Old plugin versions', 'type' => 'files', 'days' => 0, 'min_days' => 0, 'auto_ok' => false,
                'list' => static fn(int $days): array => self::oldPluginVersions(),
                'help' => 'Version folders older than the one installed. Newer ones waiting for an upgrade are left alone. By hand only.'],
        ];
    }

    private static function oldLogs(int $days): array
    {
        $dir = defined('DIR_FS_LOGS') ? rtrim(DIR_FS_LOGS, '/') : DIR_FS_CATALOG . 'logs';
        $out = [];
        foreach (glob($dir . '/*.log') ?: [] as $path) {
            if (is_file($path) && filemtime($path) < time() - $days * 86400) {
                $out[$path] = basename($path) . ' (' . ZenxHouseCleaning::bytes(filesize($path)) . ')';
            }
        }
        return $out;
    }

    private static function oldPluginVersions(): array
    {
        $out = [];
        foreach (ZenxHouseCleaning::rows("SELECT unique_key, version FROM " . DB_PREFIX . "plugin_control WHERE status > 0 AND version <> ''") as $p) {
            $base = DIR_FS_CATALOG . 'zc_plugins/' . basename((string)$p['unique_key']);
            if (!is_dir($base . '/' . $p['version'])) {
                continue; // installed folder not found: touch nothing
            }
            foreach (glob($base . '/v*', GLOB_ONLYDIR) ?: [] as $dir) {
                if (version_compare(ltrim(basename($dir), 'v'), ltrim((string)$p['version'], 'v'), '<')) {
                    $out[$dir] = $p['unique_key'] . ' ' . basename($dir) . ' (installed: ' . $p['version'] . ')';
                }
            }
        }
        return $out;
    }

    private static function unusedImages(int $days): array
    {
        static $cache = [];
        if (isset($cache[$days])) {
            return $cache[$days];
        }
        $root = DIR_FS_CATALOG . 'images/';
        $used = [];
        $stems = [];
        foreach ([['products', 'products_image'], ['categories', 'categories_image'], ['manufacturers', 'manufacturers_image'], ['banners', 'banners_image'],
                     ['products_attributes', 'attributes_image'], ['record_artists', 'artists_image'], ['record_company', 'record_company_image']] as [$table, $col]) {
            if (isset(ZenxHouseCleaning::columns(DB_PREFIX . $table)[$col])) {
                foreach (ZenxHouseCleaning::rows("SELECT " . $col . " AS f FROM " . DB_PREFIX . $table . " WHERE " . $col . " <> ''") as $r) {
                    $f = strtolower(ltrim((string)$r['f'], '/'));
                    $used[$f] = true;
                    $stems[preg_replace('/\.[a-z0-9]+$/', '', $f)] = true;
                }
            }
        }
        if ($used === [] || !is_dir($root)) {
            return $cache[$days] = []; // no product pictures known: flag nothing
        }
        // A picture named anywhere in page text or a setting counts as used.
        $named = [];
        foreach (['products_description' => 'products_description', 'categories_description' => 'categories_description', 'ezpages_content' => 'pages_html_text',
                     'ezpages' => 'pages_html_text', 'banners' => 'banners_html_text', 'configuration' => 'configuration_value'] as $table => $col) {
            if (isset(ZenxHouseCleaning::columns(DB_PREFIX . $table)[$col])) {
                foreach (ZenxHouseCleaning::rows("SELECT " . $col . " AS f FROM " . DB_PREFIX . $table . " WHERE " . $col . " LIKE '%.%'") as $r) {
                    preg_match_all('#[^"\'()<>=/\\\\?]+\.(?:jpe?g|png|gif|webp)#', strtolower(rawurldecode((string)$r['f'])), $m);
                    foreach ($m[0] as $name) {
                        $named[trim($name)] = true;
                    }
                }
            }
        }
        $skip = array_filter(array_map('trim', explode(',', strtolower(ZenxHouseCleaning::setting('ZENX_HC_IMAGE_SKIP')))));
        $checkRoot = ZenxHouseCleaning::setting('ZENX_HC_IMAGE_ROOT') === '1';
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($it as $file) {
            if (!$file->isFile() || $file->isLink() || !preg_match('/\.(jpe?g|png|gif|webp)$/i', $file->getFilename()) || $file->getMTime() > time() - $days * 86400) {
                continue;
            }
            $rel = substr($file->getPathname(), strlen($root));
            $parts = explode('/', strtolower($rel));
            $sized = count($parts) > 1 && in_array($parts[0], ['medium', 'large'], true);
            if ($sized) {
                array_shift($parts); // large/x_LRG.jpg belongs to x.jpg
            }
            if (array_intersect(array_slice($parts, 0, -1), $skip) !== [] || (count($parts) === 1 && !$checkRoot)) {
                continue;
            }
            $plain = implode('/', $parts);
            if (isset($used[$plain]) || isset($named[strtolower($file->getFilename())])) {
                continue;
            }
            $stem = preg_replace('/\.[a-z0-9]+$/', '', $plain);
            if ($sized) {
                $stem = preg_replace('/_(med|lrg)$/', '', $stem);
            }
            // Extra pictures are name_something beside the main one.
            $slash = strrpos($stem, '/');
            $belongs = isset($stems[$stem]);
            while (!$belongs && ($at = strrpos($stem, '_')) !== false && ($slash === false || $at > $slash)) {
                $stem = substr($stem, 0, $at);
                $belongs = isset($stems[$stem]);
            }
            if (!$belongs) {
                $out[$file->getPathname()] = 'images/' . $rel . ' (' . ZenxHouseCleaning::bytes($file->getSize()) . ')';
            }
        }
        ksort($out);
        return $cache[$days] = $out;
    }

    private static function zenx(): array
    {
        $g = 'zenX modules';
        $old = 'DATE_SUB(NOW(), INTERVAL {days} DAY)';
        return [
            'quotes' => ['group' => $g, 'label' => 'Quotes: expired, declined or never sent', 'table' => 'zenx_quote_quotes', 'key' => ['quote_id'], 'days' => 1095,
                'where' => "(orders_id IS NULL OR orders_id = 0) AND status <> 'converted' AND COALESCE(last_modified, date_added) < $old"
                    . " AND (status = 'declined' OR (status IN ('sent','viewed','new') AND expiry_date IS NOT NULL AND expiry_date < CURDATE()) OR (status = 'draft' AND sent_date IS NULL))",
                'needs' => ['status', 'orders_id', 'expiry_date', 'sent_date', 'last_modified', 'date_added'], 'label_sql' => "CONCAT_WS(' ', quote_number, status, customer_name, total)",
                'children' => [['zenx_quote_items', ['quote_id' => 'quote_id']], ['zenx_quote_history', ['quote_id' => 'quote_id']],
                    ['zenx_quote_versions', ['quote_id' => 'quote_id']], ['zenx_quote_reminders', ['quote_id' => 'quote_id']]],
                'help' => 'A quote that became an order is never removed.'],
            'returns' => ['group' => $g, 'label' => 'Returns: finished, with no money involved', 'table' => 'zenx_rma_requests', 'key' => ['rma_id'], 'days' => 2555,
                'where' => "status IN ('completed','denied','closed','cancelled') AND (refund_amount IS NULL OR refund_amount = 0) AND (resolution IS NULL OR resolution NOT IN ('refund','store_credit','exchange'))"
                    . " AND (exchange_order_id IS NULL OR exchange_order_id = 0) AND COALESCE(completed_date, last_modified, date_added) < $old",
                'needs' => ['status', 'refund_amount', 'resolution', 'exchange_order_id', 'completed_date', 'last_modified', 'date_added'],
                'label_sql' => "CONCAT_WS(' ', rma_number, status, customer_name)", 'children' => [['zenx_rma_items', ['rma_id' => 'rma_id']], ['zenx_rma_history', ['rma_id' => 'rma_id']]],
                'help' => 'A return tied to a refund, store credit or exchange is never removed.'],
            'fraud' => ['group' => $g, 'label' => 'Fraud Guard: cleared flags', 'table' => 'zenx_fraud_flags', 'key' => ['flag_id'], 'days' => 1095,
                'where' => "status = 'cleared' AND COALESCE(reviewed_at, last_modified, date_added) < $old", 'needs' => ['status', 'reviewed_at', 'last_modified', 'date_added'],
                'label_sql' => "CONCAT_WS(' ', 'order', orders_id, customers_email)", 'help' => 'Open flags and the blocklist are never removed.'],
            'carthistory' => ['group' => $g, 'label' => 'Cart Abandonment: send history', 'table' => 'zenx_abandoned_cart_history', 'key' => ['history_id'], 'days' => 90,
                'where' => "date_added < $old", 'needs' => ['date_added'], 'label_sql' => "CONCAT_WS(' ', date_added, email_address, status)"],
            'expiry' => ['group' => $g, 'label' => 'Expiry Tracker: expired batches', 'table' => 'zenx_adhesive_expiry_batches', 'key' => ['id'],
                'where' => 'expiry_date IS NOT NULL AND expiry_date < DATE_SUB(CURDATE(), INTERVAL {days} DAY)', 'needs' => ['expiry_date'],
                'label_sql' => "CONCAT_WS(' ', 'product', products_id, 'expired', expiry_date)"],
            'samples' => ['group' => $g, 'label' => 'Sample Orders: finished requests', 'table' => 'zenx_sample_orders', 'key' => ['sample_order_id'], 'days' => 1095,
                'where' => "status IN ('shipped','completed','cancelled') AND COALESCE(date_modified, date_added) < $old", 'needs' => ['status', 'date_modified', 'date_added'],
                'label_sql' => "CONCAT_WS(' ', status, customer_name, total)", 'children' => [['zenx_sample_order_items', ['sample_order_id' => 'sample_order_id']]]],
            'checkdrafts' => ['group' => $g, 'label' => 'Check Generator: unfinished drafts', 'table' => 'zenx_check_drafts', 'key' => ['draft_id'],
                'where' => "status IN ('draft','paused') AND COALESCE(last_modified, date_added) < $old", 'needs' => ['status', 'last_modified', 'date_added'],
                'label_sql' => "CONCAT_WS(' ', draft_number, payee_name, amount)", 'help' => 'Saved, deposited and cleared checks are never removed.'],
        ];
    }

    // ---- other plugins -----------------------------------------

    private static function providers(): array
    {
        $raw = [];
        if (isset($GLOBALS['zco_notifier'])) {
            $GLOBALS['zco_notifier']->notify('NOTIFY_ZENX_HOUSE_CLEANING_PROVIDERS', [], $raw);
        }
        foreach (ZenxHouseCleaning::rows("SELECT unique_key, version FROM " . DB_PREFIX . "plugin_control WHERE status = 1") as $p) {
            $file = DIR_FS_CATALOG . 'zc_plugins/' . basename((string)$p['unique_key']) . '/' . basename((string)$p['version']) . '/admin/includes/extra_datafiles/zenx_house_cleaning_provider.php';
            if (is_file($file)) {
                try {
                    $def = include $file;
                } catch (Throwable $e) {
                    continue;
                }
                if (is_array($def)) {
                    foreach (isset($def['table']) ? [$def] : $def as $k => $d) {
                        if (is_array($d)) {
                            $raw[$d['key'] ?? $k] = $d;
                        }
                    }
                }
            }
        }
        $out = [];
        foreach ((array)$raw as $key => $d) {
            $task = is_array($d) ? self::fromProvider($d) : null;
            $key = strtolower(substr(preg_replace('/[^A-Za-z0-9_]/', '', (string)($d['key'] ?? $key)), 0, 30));
            if ($task !== null && $key !== '') {
                $out['mod_' . $key] = $task;
            }
        }
        return $out;
    }

    private static function fromProvider(array $d): ?array
    {
        $ident = static fn($v): bool => is_string($v) && preg_match('/^[A-Za-z0-9_]+$/', $v) === 1;
        if (!$ident($d['table'] ?? null) || !$ident($d['id'] ?? null) || self::isProtected($d['table'])) {
            return null;
        }
        $dates = array_values(array_filter((array)($d['date_columns'] ?? ['date_added']), $ident)) ?: ['date_added'];
        $parts = [(count($dates) > 1 ? 'COALESCE(' . implode(', ', $dates) . ')' : $dates[0]) . ' < DATE_SUB(NOW(), INTERVAL {days} DAY)'];
        $status = $ident($d['status_column'] ?? null) ? $d['status_column'] : 'status';
        $needs = array_merge(array_values(array_filter((array)($d['columns'] ?? []), $ident)), $dates);
        if (!empty($d['statuses'])) {
            $parts[] = $status . ' IN (' . implode(',', array_map(static fn($v) => "'" . zen_db_input((string)$v) . "'", (array)$d['statuses'])) . ')';
            $needs[] = $status;
        }
        if (!empty($d['extra_where'])) {
            $parts[] = '(' . $d['extra_where'] . ')';
        }
        if (!empty($d['never_purge_where'])) {
            $parts[] = 'NOT (' . $d['never_purge_where'] . ')';
        }
        $children = [];
        foreach ((array)($d['children'] ?? []) as $c) {
            if (is_array($c) && $ident($c[0] ?? null) && $ident($c[1] ?? null) && !self::isProtected($c[0])) {
                $children[] = [$c[0], [$c[1] => $d['id']]];
            }
        }
        return ['label' => mb_substr((string)($d['label'] ?? $d['table']), 0, 80), 'help' => mb_substr((string)($d['note'] ?? ''), 0, 300), 'table' => $d['table'],
            'key' => [$d['id']], 'where' => implode(' AND ', $parts), 'needs' => $needs, 'children' => $children, 'days' => max(1, (int)($d['days'] ?? 1095)),
            'label_sql' => $ident($d['label_column'] ?? null) ? $d['label_column'] : ''];
    }

    // ---- the store owner's own rules ---------------------------

    /** Zen Cart's own records and money records: never for rules or plugins. */
    public static function isProtected(string $table): bool
    {
        $name = strtolower($table);
        if (DB_PREFIX !== '' && str_starts_with($name, strtolower(DB_PREFIX))) {
            $name = substr($name, strlen(DB_PREFIX));
        }
        $core = '/^(address_|admin|authorizenet|banners|categories|configuration|countries|coupon|currencies|customers|db_cache|email_archive|ezpages|featured|geo_zones|'
            . 'group_pricing|languages|layout_boxes|manufacturers|media_|meta_tags|music_genre|newsletters|orders|paypal|plugin_|product|project_version|query_builder|'
            . 'record_|reviews|salemaker|sessions|specials|tax_|template_select|upgrade_|whos_online|zones)/';
        return preg_match($core, $name) === 1
            || preg_match('/^zenx_(hc_|checks_|house_credit|order_|hosting_|recurring_|sm_books|purchase_|supplier_|time_clock_|fraud_blocklist)|payment|refund|ledger|invoice|payroll|transaction/', $name) === 1;
    }

    private static function ownRules(): array
    {
        if (!ZenxHouseCleaning::tableExists(DB_PREFIX . 'zenx_hc_rules')) {
            return [];
        }
        $out = [];
        foreach (ZenxHouseCleaning::rows("SELECT * FROM " . DB_PREFIX . "zenx_hc_rules ORDER BY label") as $r) {
            $task = self::fromRule($r);
            if ($task !== null) {
                $out['rule_' . (int)$r['rule_id']] = $task;
            }
        }
        return $out;
    }

    /** Null when the rule does not match the database. */
    public static function fromRule(array $r): ?array
    {
        $table = (string)$r['table_name'];
        $cols = preg_match('/^[A-Za-z0-9_]+$/', $table) ? ZenxHouseCleaning::columns(DB_PREFIX . $table) : [];
        $primary = array_keys(array_filter($cols));
        if ($cols === [] || $primary === [] || self::isProtected($table) || !isset($cols[$r['date_column']])) {
            return null;
        }
        $date = '`' . $r['date_column'] . '`';
        $where = $date . " > '1000-01-01' AND " . $date . ' < DATE_SUB(NOW(), INTERVAL {days} DAY)';
        $values = array_filter(array_map('trim', explode(',', (string)$r['status_values'])), 'strlen');
        if ($r['status_column'] !== '' || $values) {
            if (!isset($cols[$r['status_column']]) || !$values) {
                return null; // never widen a rule by dropping its filter
            }
            $where .= ' AND `' . $r['status_column'] . '` IN (' . implode(',', array_map(static fn($v) => "'" . zen_db_input($v) . "'", $values)) . ')';
        }
        $children = [];
        if ($r['child_table'] !== '') {
            $child = preg_match('/^[A-Za-z0-9_]+$/', (string)$r['child_table']) ? ZenxHouseCleaning::columns(DB_PREFIX . $r['child_table']) : [];
            if (count($primary) !== 1 || !isset($child[$r['child_column']]) || self::isProtected((string)$r['child_table'])) {
                return null;
            }
            $children[] = [(string)$r['child_table'], [(string)$r['child_column'] => $primary[0]]];
        }
        return ['label' => (string)$r['label'], 'help' => 'Your rule for the table ' . $table . '.', 'table' => $table, 'key' => $primary, 'where' => $where,
            'needs' => [$r['date_column']], 'children' => $children, 'days' => (int)$r['days'], 'label_sql' => $date];
    }
}

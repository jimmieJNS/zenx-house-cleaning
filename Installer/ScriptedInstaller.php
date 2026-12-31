<?php
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

class ScriptedInstaller extends ScriptedInstallBase
{
    protected function executeInstall()
    {
        $this->setup();
        parent::executeInstall();
    }

    protected function executeUpgrade($oldVersion = null)
    {
        $this->setup();
        parent::executeUpgrade($oldVersion);
    }

    private function setup(): void
    {
        global $db;
        require_once dirname(__DIR__) . '/admin/includes/classes/ZenxHouseCleaning.php';
        ZenxHouseCleaning::ensureSchema();
        foreach (ZenxHouseCleaning::SETTINGS as $key => $def) {
            if ($db->Execute("SELECT configuration_id FROM " . TABLE_CONFIGURATION . " WHERE configuration_key = '" . $key . "'")->EOF) {
                ZenxHouseCleaning::saveSetting($key, $def[1]);
            }
        }
        // Superuser only: this page removes data. Grant others in Admin Profiles.
        zen_deregister_admin_pages(['toolsZenxHouseCleaner']);
        zen_register_admin_page('toolsZenxHouseCleaner', 'BOX_TOOLS_ZENX_HOUSE_CLEANER', 'FILENAME_ZENX_HOUSE_CLEANER', '', 'tools', 'Y', 26);
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES . " (profile_id, page_key) SELECT profile_id, 'toolsZenxHouseCleaner' FROM " . TABLE_ADMIN_PROFILES . " WHERE profile_id = 1");
    }

    protected function executeUninstall()
    {
        global $db;
        require_once dirname(__DIR__) . '/admin/includes/classes/ZenxHouseCleaning.php';
        $db->Execute("DELETE FROM " . TABLE_ADMIN_PAGES_TO_PROFILES . " WHERE page_key = 'toolsZenxHouseCleaner'");
        zen_deregister_admin_pages(['toolsZenxHouseCleaner']);
        $db->Execute("DELETE FROM " . TABLE_CONFIGURATION . " WHERE configuration_key LIKE 'ZENX\\_HC\\_%'");
        // Held items are deliberately left behind: uninstalling must not
        // destroy the only copy of something that was removed.
        $held = ZenxHouseCleaning::tableExists(DB_PREFIX . 'zenx_hc_holding')
            && !$db->Execute("SELECT hold_id FROM " . DB_PREFIX . "zenx_hc_holding LIMIT 1")->EOF;
        foreach (['zenx_hc_keep', 'zenx_hc_log', 'zenx_hc_rules'] as $t) {
            $db->Execute("DROP TABLE IF EXISTS " . DB_PREFIX . $t);
        }
        if (!$held) {
            $db->Execute("DROP TABLE IF EXISTS " . DB_PREFIX . "zenx_hc_holding");
        }
        parent::executeUninstall();
    }
}

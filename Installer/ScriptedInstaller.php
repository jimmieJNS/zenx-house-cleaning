<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX House Cleaning installer.
 * Split out of zenX Admin v1.0.54: the Tools page registration,
 * ZENX_RETENTION_* settings and audit/archive tables are the same
 * ones zenX Admin created, so installing this plugin over a store
 * that had House Cleaning in zenX Admin preserves every setting
 * and record. seedConfig() only inserts missing rows.
 * @license GNU General Public License v2.0
 */
class ScriptedInstaller extends ScriptedInstallBase
{
    private function zenxRegisterPage(): void
    {
        global $db;
        zen_deregister_admin_pages(['toolsZenxHouseCleaning']);
        zen_register_admin_page('toolsZenxHouseCleaning', 'BOX_TOOLS_ZENX_HOUSE_CLEANING',
            'FILENAME_ZENX_HOUSE_CLEANING', '', 'tools', 'Y', 26);
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES . " (profile_id, page_key)
            SELECT profile_id, 'toolsZenxHouseCleaning' FROM " . TABLE_ADMIN_PROFILES . "
            WHERE profile_id = 1 OR profile_name = 'Superuser'");
        require_once dirname(__DIR__) . '/admin/includes/classes/ZenxHouseCleaning.php';
        ZenxHouseCleaning::ensureSchema();
        ZenxHouseCleaning::seedConfig();
    }

    protected function executeInstall()
    {
        $this->zenxRegisterPage();
        parent::executeInstall();
    }

    protected function executeUpgrade($oldVersion = null)
    {
        $this->zenxRegisterPage();
        parent::executeUpgrade($oldVersion);
    }

    protected function executeUninstall()
    {
        global $db;
        $db->Execute("DELETE FROM " . TABLE_ADMIN_PAGES_TO_PROFILES . "
            WHERE page_key = 'toolsZenxHouseCleaning'");
        zen_deregister_admin_pages(['toolsZenxHouseCleaning']);
        require_once dirname(__DIR__) . '/admin/includes/classes/ZenxHouseCleaning.php';
        ZenxHouseCleaning::removeConfig();
        $db->Execute("DROP TABLE IF EXISTS " . ZenxHouseCleaning::auditTable());
        $db->Execute("DROP TABLE IF EXISTS " . ZenxHouseCleaning::archivedTable());
        $db->Execute("DROP TABLE IF EXISTS " . ZenxHouseCleaning::excludedTable());
        $db->Execute("DROP TABLE IF EXISTS " . ZenxHouseCleaning::reviewedTable());
        parent::executeUninstall();
    }
}

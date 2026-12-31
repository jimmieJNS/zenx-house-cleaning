<?php
/**
 * @license GNU General Public License v2.0
 */
return [
    'pluginVersion' => 'v1.0.0',
    'pluginName' => 'zenX House Cleaning',
    'pluginDescription' => 'Data retention for Zen Cart: per-module archive/purge settings (Quotes, Returns, Fraud Guard, Cart Abandonment, Expiry Tracker, Sample Orders, Check drafts, logs, db_cache, plus provider modules), dry-run counts, Review records before anything deletes, purge defaults OFF, export before purge, money records never purged, audit log and a cron-ready runner. Modules that are not installed are skipped and never queried. Split out of zenX Admin in v1.0.0 - existing ZENX_RETENTION_* settings and audit/archive tables carry over untouched. Installing deletes nothing.',
    'pluginAuthor' => 'zenX',
    'pluginId' => 0,
    'minZcVersion' => '2.0.0',
    'zcVersions' => ['v200', 'v201', 'v202', 'v210', 'v211', 'v220', 'v221', 'v222', 'v223'],
    'changelog' => 'v1.0.0 2026-12-30: split out of zenX Admin (was v1.0.52-v1.0.54 there) into its own plugin. Same Tools > zenX House Cleaning page, settings, tables, provider registry, Review records and cron runner; nothing is reset or deleted on install.',
    'pluginGroups' => [],
];

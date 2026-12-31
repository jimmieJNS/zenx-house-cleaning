# zenX House Cleaning

Data retention for Zen Cart, split out of zenX Admin. Tools > zenX House Cleaning (Superuser only).

Install/upgrade through Modules > Plugin Manager. Installing deletes nothing; purge defaults OFF. Existing ZENX_RETENTION_* settings and audit/archive tables from zenX Admin v1.0.52-v1.0.54 carry over untouched.

Cron: `php zc_plugins/ZenxHouseCleaning/v1.0.0/cron/zenx_house_cleaning_cron.php` (dry run) or `--run`.

## House Cleaning providers (for other module authors)

House Cleaning works with only the modules a store has installed.
A module that is absent, disabled, or whose table is missing
columns House Cleaning needs is shown as not installed, its row is
disabled, and it is never queried - no errors. That applies to the
built-in rows and to registered providers alike.

To plug your own module in, add ONE file to your plugin:

`zc_plugins/<YourPlugin>/<version>/admin/includes/extra_datafiles/zenx_house_cleaning_provider.php`

It is only read while your plugin is enabled in Plugin Manager
(and it also works from the House Cleaning cron runner). Return:

```php
<?php
return [
    'key' => 'WIDGETS',              // A-Z 0-9 _, max 24 chars; settings become ZENX_RETENTION_WIDGETS_*
    'label' => 'Widgets',
    'table' => 'zenx_widgets',       // without DB prefix
    'id' => 'widget_id',
    'archive' => 365,                // default archive-after days
    'purge' => 1095,                 // default purge-after days (purge switch still defaults OFF)
    'note' => 'Finished widgets only. Widgets tied to an order are never purged.',
    'statuses' => ['completed', 'cancelled'],   // eligible statuses
    'status_column' => 'status',
    'date_columns' => ['completed_date', 'date_added'], // COALESCE, age counts from here
    'never_purge_where' => 'orders_id > 0',     // SQL fragment; matching rows never purge
    'extra_where' => '',                          // optional extra eligibility SQL
    'columns' => ['orders_id'],                   // every column your fragments/review use
    'children' => [['zenx_widget_items', 'widget_id']], // deleted with the parent on purge
    'review' => [                                 // Review records list fields (column or SQL expression)
        'reference' => 'widget_number',
        'date' => 'COALESCE(completed_date, date_added)',
        'status' => 'status',
        'customer' => "CONCAT_WS(' ', customer_name, customer_email)",
        'amount' => 'total',
        'detail' => 'memo',
    ],
];
```

That is all: your module gets a House Cleaning row with archive /
purge days, purge switch (default off), export-before-purge,
dry-run counts, Review records with exclude/confirm, audit entries
and the cron runner - no House Cleaning code edits. Declare every
column your SQL fragments touch in `columns` (plain review columns
and date/status columns are added automatically); if any is missing
on a store, your row is skipped instead of erroring. For criteria
the declarative fields cannot express, return a
`'where' => function (string $kind, int $days): string { ... }`
callable returning the eligibility WHERE instead. An observer on
`NOTIFY_ZENX_HOUSE_CLEANING_PROVIDERS` adding the same array to
`$providers` also works in admin requests, but the file is
preferred because cron reads it too.

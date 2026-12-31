# zenX House Cleaning (Zen Cart 2.x plugin)

Clears old records, leftovers and unused files from a store, with Restore.

## Install
1. Back up your database.
2. Upload the `zc_plugins` folder to your store root.
3. Admin > Modules > Plugin Manager > zenX House Cleaning > Install.
4. Open Admin > Tools > zenX House Cleaning. Only Superusers have access until you grant it.

## Using it
* **Clean up**: press Review, tick items, then "Clean up ticked" or "Always keep".
* **Restore**: removed items are kept 30 days (changeable).
* **Automatic**: off for every task until you tick it. It runs only from the scheduled job, which you also switch on under Settings.

Not restorable: expired sessions and database cache. The admin activity log is saved to a CSV file instead of the Restore area; download it from the Restore tab. Zen Cart's payment-card rules ask for 12 months of that history, so keep the files.

## Scheduled job
The exact command is shown under Settings. Run it daily. Without `--run` it only counts.

## Cleaning other modules' data
**No code:** add a rule under "My own rules" (table, date column, days, optional statuses and related table).

**For module authors:** add `admin/includes/extra_datafiles/zenx_house_cleaning_provider.php` to your plugin:

```php
<?php
return [
    'key' => 'mytickets',              // unique, letters/numbers/_
    'label' => 'My Module: closed tickets',
    'table' => 'my_tickets',           // without the database prefix
    'id' => 'ticket_id',
    'days' => 365,
    'date_columns' => ['date_closed', 'date_added'],
    'statuses' => ['closed'],          // optional
    'status_column' => 'status',       // optional
    'label_column' => 'subject',       // optional
    'note' => 'Open tickets are never removed.',
    'children' => [['my_ticket_notes', 'ticket_id']],
];
```
Return a list of these arrays for several tables. An observer can instead fill the array on `NOTIFY_ZENX_HOUSE_CLEANING_PROVIDERS`.

Zen Cart's own tables and money records are refused for rules and providers.

## Uninstall
Removes its menu, settings and tables. If items are still in the Restore area, that one table is left so nothing is lost. Held and exported files stay in `logs/zenx_house_cleaning`.

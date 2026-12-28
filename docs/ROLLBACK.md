# Rollback

This page is for site owners and support who need to go back to an earlier version of Performant Private Analytics, or stop using it and remove it. Each claim here is checked against `uninstall.php`, `src/Lifecycle.php` and `src/Store/Tables.php`.

## Going back to the previous version

Version 0.1.0 is the first release, so there is no earlier zip to go back to. Stopping it is covered by "Deactivate" and "Delete" below.

For a later release, the previous zip is the rollback:

1. Keep the zip of the version you are on before you update. The readme of each version lists its changes.
2. If you want the counts kept, open Analytics → Tools and tick "Keep data on uninstall", then press Save. Do this before you delete anything.
3. Deactivate the plugin, then delete it.
4. Upload the previous zip, activate it, and open Analytics to check the numbers are there.

Database changes so far only add. Version 2 (0.1.0) adds the not-found table and one option; it changes no existing row. So an older version can run on the newer tables, and the newer table is left alone until you use a version that reads it. If an older version reports that its tables are missing, press Repair tables on its Analytics screen.

## What deactivating does

- Counting stops at once: the beacon is no longer printed, because the plugin's code does not load.
- Its two scheduled jobs are removed (`perfanalytics_flush` and `perfanalytics_cleanup`, in `Lifecycle::deactivate()`).
- Nothing else is removed. Counts, settings and the uploads folder are kept, so views not yet saved to the tables wait there until the plugin runs again.

## What deleting leaves in the database and files

Deleting the plugin runs `Lifecycle::uninstall()` on every site of a multisite network, with each site's own "keep data" choice. Without "keep data", everything below goes. With "keep data" ticked, only the rows marked **kept** stay.

| What | Where | Removed by delete | With "keep data" |
| --- | --- | --- | --- |
| Tables (4) | `{prefix}perfanalytics_paths`, `_page_days`, `_referrer_days`, `_notfound_days` | Yes | Kept |
| Settings | `perfanalytics_count_logged_in`, `perfanalytics_count_other`, `perfanalytics_retention_months`, `perfanalytics_keep_data`, `perfanalytics_db_version` | Yes | Kept |
| Buffer state | option `perfanalytics_state` (last flush, last error, dropped count) | Yes | Removed (it describes the buffer, not the counts) |
| Buffered views | the folder `wp-content/uploads/performant-private-analytics/` (per site) | Yes | Removed |
| Scheduled jobs | `perfanalytics_flush`, `perfanalytics_cleanup` (including any single cleanup event) | Yes | Removed |

Nothing else is stored: no cookies, no transients, no user meta, no files outside that uploads folder. The every-minute schedule is added by code and stores nothing.

On a multisite network, deleting a site (`wp_uninitialize_site`) removes that site's tables, options, buffer and jobs, whatever its "keep data" choice. It is not kept, because the site no longer exists.

## Checking nothing is left

After a delete without "keep data", these should all return nothing:

```sh
wp option list --search='perfanalytics_*'
wp db query "SHOW TABLES LIKE '%perfanalytics%'"
wp cron event list | grep perfanalytics
```

The uploads folder should be gone from `wp-content/uploads/`.

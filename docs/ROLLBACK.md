# Rolling back Performant Redirects

This note says how to go back to the previous zip, what the plugin leaves in the database, and what deactivating stops. Each claim names the code that makes it. SPEC §9 (Data) and §14 (Install, upgrade, deactivate, uninstall) hold the full list.

## Before you change anything

1. Keep the zip of the version you are on, so you can put it back.
2. Tick **Keep redirects and the log when the plugin is deleted** on Tools → Redirects → Settings, and save. Only then is it safe to delete the plugin. Deleting it with the box unticked removes the redirects, the log, the hit counts and the settings, on every site of a network (`uninstall.php`, `Lifecycle::uninstall()`).

## Going back to the previous zip

1. Deactivate the plugin. Deactivation keeps all data (see below).
2. Replace the plugin's folder with the previous version's: upload the old zip with "Replace current with uploaded", or replace the folder over SFTP. Do **not** delete the plugin first unless the keep box is ticked. WordPress runs the uninstall step when a plugin is deleted, not when it is replaced.
3. Activate the plugin. Activation creates any missing table (`Lifecycle::activate()`, `Lifecycle::install_site()`).
4. Check the result (see "After a rollback" below).

## What the plugin leaves in the database

Each item is per site. On a network it is repeated on every site where the plugin ran.

| Item | Where | Removed on uninstall |
| --- | --- | --- |
| Rules table | `{prefix}perfredir_rules` | yes, unless keep is ticked |
| 404 log table | `{prefix}perfredir_log` | yes, unless keep is ticked |
| Settings | option `perfredir_settings` | yes, unless keep is ticked |
| Schema version | option `perfredir_db_version` | yes, unless keep is ticked |
| Log row count | option `perfredir_log_rows` | yes, unless keep is ticked |
| Skipped address changes | option `perfredir_skipped_changes` | yes, unless keep is ticked |
| Short-lived notices, CSV check results, import progress, prune lock | transients `perfredir_*` | yes, unless keep is ticked (they also expire) |
| Daily prune event | `perfredir_prune` | always |
| Log clear steps | `perfredir_clear_log` | always |

Keep is ticked: the tables, options and transients stay, and only the two scheduled events are removed. Source: `Lifecycle::uninstall_site()`, `Lifecycle::OPTIONS`, `Lifecycle::EVENT_HOOKS`.

Apart from data in the database, the plugin leaves nothing behind. It never writes `.htaccess` or server configuration. The one file it writes is a CSV that someone exports with `wp performant-redirects export <file>`; delete that file yourself.

## What deactivating does

- **Stops:** the daily prune event (`Lifecycle::deactivate()` clears `perfredir_prune`). Redirects, the 404 log and the address-change watcher stop too, because an inactive plugin loads none of its hooks.
- **Keeps:** every row, option and transient in the table above.
- **Does not stop:** a "Clear log" that is already running. `LogPruner` schedules its steps as single WordPress cron events, and deactivation does not clear `perfredir_clear_log`. A step that falls due while the plugin is off runs with no code attached and does nothing, so the clear may stop partway. After reactivating, check the log and press **Clear log** again if rows remain. (Found during this release check; tracked as a follow-up issue, not fixed here.)

## After a rollback

- Tools → Redirects opens with no "table is missing" notice.
- Settings → Copy diagnostics shows **Tables: OK** and the expected schema version.
- A known redirect still works: request its old address and check the response code and the target.
- `wp performant-redirects list --format=count` returns the number of rules you expect.

## Downgrading from 0.2.x to 0.1.0

- **Checked in code:** the 0.2 schema changes only add columns (`hits`, `last_hit`, `origin`, `query_path_key`) and two settings keys (`redirect_on_change`, `count_hits`). The new columns have defaults, and nothing drops them on downgrade, so 0.1.0 can read the rules table.
- **Not checked:** this repository has no release tags or 0.1.0 source history, so the behaviour of 0.1.0 on a 0.2 database was not run. Before relying on a downgrade, run it on a copy of the site and confirm the points below.
- **Expected but not verified:** query-string rules saved on 0.2 may stop applying on 0.1.0 (0.1.0 matches exact and wildcard rules only); rules the plugin made automatically (`origin = auto`) show as ordinary rules; hit counts are ignored.

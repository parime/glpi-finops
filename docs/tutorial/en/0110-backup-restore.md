### Back up and restore the plugin data

The plugin backs up its data before changing or deleting it: an uninstallation made by mistake or
an update that fails halfway does not lose the data. Common component of all our plugins
(`glpi-plugin-template`).

**What is saved**: all the plugin tables (structure and rows: cost imports and lines, resources,
AWS accounts, Azure subscriptions, OVHcloud and Sangfor accounts, budgets, chargeback rules,
anomalies, time credits, accounting exports...), its settings (**Setup > Plugins > FinOps**) and
its right in each profile. Not saved: the GLPI objects (budgets, contracts, tickets, assets), which
the uninstallation does not delete; the settings of the plugin automatic actions, notifications
and display preferences, which the reinstallation creates again with their default values.

**When**:

- **before the uninstallation**: full export. If the export fails (full disk, directory not
  writable), the uninstallation stops with a message, **nothing is deleted** and the plugin stays
  installed, with its automatic actions;
- **before each update**: copy `pre-update-<version>.jsonl.gz`. It is **never overwritten**: if the
  update fails and is run again, the copy keeps the state from before the first attempt. If the
  copy fails, the update is not run;
- **on demand**: `php bin/console plugins:finops:backup:create`.

**Where**: `files/_plugins/finops/backups/` (in the GLPI files directory, outside the web root),
readable by the web server account only. No GLPI page lists or downloads these files: everything
goes through the server console.

**Restore** (console, in the GLPI directory, with the web server account):

```sh
php bin/console plugins:finops:backup:list                        # existing backups
php bin/console plugins:finops:backup:restore <file>              # simulation: nothing is written
php bin/console plugins:finops:backup:restore <file> --apply      # restore
php bin/console plugins:finops:backup:rollback [--apply]          # copy from before the last update
```

The list gives, for each file, the **data version** it holds and, for a copy taken before an
update, the version the update was going to (**Before update to**).

1. After an uninstallation, **first reinstall and enable the plugin** (the commands only exist for
   an enabled plugin), then restore the `uninstall-<date>-<time>.jsonl.gz` file.
2. The simulation shows, table by table, the number of rows in the backup and the number of current
   rows they would replace. With `--apply`, the replaced state is saved first
   (`pre-restore-<date>-<time>.jsonl.gz`).
3. Data older than the installed plugin (or a copy from before an update) set the plugin back to
   **to be updated**: run its update (**Setup > Plugins**) to replay the migration, then enable it.
   Data from a newer version are refused.
4. The files are signed with the GLPI encryption key (`config/glpicrypt.key`): a file that was
   changed, truncated or comes from another GLPI instance is refused before anything is written. To
   restore on another server, the same key is needed.

**If the plugin no longer enables after a failed update**: GLPI only loads the commands of an
enabled plugin. To run the rollback, set the plugin back to "enabled" for the version of its files
(version shown in **Setup > Plugins**), on a backed-up database:

```sql
UPDATE glpi_plugins SET state = 1, version = '<files version>' WHERE directory = 'finops';
```

then `php bin/console plugins:finops:backup:rollback` (simulation) and
`php bin/console plugins:finops:backup:rollback --apply`. The plugin is back to "to be updated":
fix the cause of the failure, then run the update again.

**Secrets**: the AWS keys, the Azure secret, the OVHcloud keys and the Sangfor credentials,
encrypted with the GLPI key, stay encrypted in the backup; on restore, they are read with that same
key. A value whose name suggests a secret without being encrypted is never copied.

**Personal data, retention**: a backup holds the plugin data, including GLPI account and user names
(import authors, budget and time credit owners). Handle these files like the GLPI database: limited
access, entry in the record of processing activities, retention period of your policy. The plugin
never deletes a backup: remove the ones no longer needed by hand.

# Getting the retired scanner tables back

The migration `drop_scanner_schema_v1`
([drop-scanner-schema.php](../includes/database/drop-scanner-schema.php)) removed the
CosmWasm scanner's schema. This page says how to put it back from a backup, if there is
one: **nothing proves that such a backup exists for any environment.** Nothing in the
plugin reads these tables or columns any more, so a restore is only needed when somebody
wants the old rows.

Restoring on staging or production changes data there. It needs the project owner's
explicit approval first.

## What the drop removed

| What | Names |
|---|---|
| Tables | `wp_bcc_cosmwasm_code_families`, `wp_bcc_cosmwasm_contracts`, `wp_bcc_discovery_runs` |
| Columns on `wp_bcc_chain_checkpoints` | `cw_discovery_state`, `cw_code_cursor`, `cw_max_code_id`, `cw_backfill_completed_at`, `cw_last_discovery_at`, `cw_metadata_refreshed_at`, `cw_last_error` |
| Column on `wp_bcc_chains` | `cosmwasm_nft_discovery_enabled` |
| Index on `wp_bcc_chain_checkpoints` | `idx_cw_discovery` (`cw_discovery_state`, `cw_last_discovery_at`) |

Every other column, index and row of the two surviving tables stayed.

## What you need

A backup made before the drop on that environment. It holds:

- the table, column and index statements, captured from `SHOW CREATE TABLE`;
- the rows: `INSERT`s for the three tables, `UPDATE`s for the eight columns;
- a manifest with a row count and a digest per table.

[scanner-schema-backup.php](../scripts/scanner-schema-backup.php) has the functions for the
statements, the `INSERT`s and the digests. It writes no file by itself. Whoever makes a
backup writes the file, the manifest and the `UPDATE`s.

Look for that file first, and don't count on finding it. Without it the old rows are gone
for good, and the rest of this page doesn't apply.

Rehearse the restore in a throwaway database on the same database engine first.

## Before you start

**Keep the current plugin code. Don't go back to an older version first.** Older code
creates the three tables again, empty, and adds the `wp_bcc_chains` column back in another
position. The restore then stops halfway with `ERROR 1060 Duplicate column name`, and the
tables exist without their rows.

1. **The drop is complete.** The option `bcc_trust_scanner_schema_dropped` is present. If it
   is absent, don't restore: the migration isn't done and can remove what you put back.
   - With nothing left to drop, it finishes by itself.
   - With something left to drop, it changes nothing until the option
     `bcc_trust_allow_drop_scanner_schema` is set, and logs "not armed". The old tables may
     then still be there with their rows; the counts in step 3 show it.
2. **The switch is off.** `bcc_trust_allow_drop_scanner_schema` is not set. The migration
   never clears it.
3. **Nothing is there yet.** All three counts must be 0:

   ```sql
   SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME IN ('wp_bcc_cosmwasm_code_families',
                         'wp_bcc_cosmwasm_contracts',
                         'wp_bcc_discovery_runs');

   SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND ((TABLE_NAME = 'wp_bcc_chain_checkpoints' AND COLUMN_NAME LIKE 'cw\_%')
        OR (TABLE_NAME = 'wp_bcc_chains' AND COLUMN_NAME = 'cosmwasm_nft_discovery_enabled'));

   SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME = 'idx_cw_discovery';
   ```

   If a count isn't 0, find out why before you go on. Remove only what the check reports.
4. **Both surviving tables are whole.** Note the row counts of `wp_bcc_chains` and
   `wp_bcc_chain_checkpoints`; they must be the same afterwards.

## Restore

The order matters.

1. **Three tables:** the backup's `CREATE TABLE` statements, unchanged.
2. **Eight columns:** the backup's `ALTER TABLE … ADD COLUMN … AFTER …` statements, in the
   order they are listed. Without the `AFTER` clauses the columns end up in another
   position.
3. **The index:** `ADD KEY idx_cw_discovery …`. Before step 2 it fails with `ERROR 1072`,
   because its columns don't exist yet.
4. **Rows:** the `INSERT`s for the three tables, then the `UPDATE`s for the columns on the
   two surviving tables. Those rows survived the drop, so they are updated, never
   inserted.
5. **Check it** (next section).
6. **Clear the cache:** `wp cache flush`. It clears the whole shared cache, so agree on the
   moment with whoever runs the server.

The statements have no `IF NOT EXISTS`: a restore that steps over something unexpected
would hide it.

## Check the result

Run all of it.

1. The row count of each table matches the manifest.
2. `bcc_trust_backup_table_digest()` per table matches the manifest exactly. `null` means
   "couldn't be read", not "empty": stop there. A matching row count alone proves nothing.
3. Column count, column order and the index's column order match. Compare type, nullable,
   default, character set and collation from `information_schema`, not the
   `SHOW CREATE TABLE` text: MySQL prints a restored column's character set where the
   original line left it out. MariaDB prints both the same.
4. The row counts of `wp_bcc_chains` and `wp_bcc_chain_checkpoints` are what they were.
5. The running code is unaffected: `ChainRepository::getById()` and
   `ChainCheckpointRepository::get()` answer as before, without the restored columns, and no
   chain shows `UNKNOWN` in the capability admin.

## Afterwards

- The restored tables stay. The migration doesn't run a second time while
  `bcc_trust_scanner_schema_dropped` is present, and a deploy doesn't touch them.
- The umbrella's schema-drift guard lists them as leftovers and stays green.
- Removing them again is a decision of its own, and it needs the project owner's approval
  like the restore. In this order:
  1. Make a fresh backup and check it.
  2. Set the switch: `wp option update bcc_trust_allow_drop_scanner_schema 1`. Without it
     the migration changes nothing and waits.
  3. Delete both options, `bcc_trust_scanner_schema_dropped` and
     `bcc_trust_migrations_all_done_signature`. The migration runs on the next request. With
     only the first one gone, the runner still counts everything as done and skips it.
  4. When `bcc_trust_scanner_schema_dropped` is back, delete the switch.

## If the drop itself reports INCOMPLETE

The migration checks every step for itself and tries again after an hour, so a
half-finished drop is a normal state. Read the reason in the log and don't repair the
schema by hand. Never write `bcc_trust_scanner_schema_dropped` yourself.

One case needs a restore: the log says that a column which should have stayed is missing.
Stop and tell the project owner.

## Related

- [drop-scanner-schema.php](../includes/database/drop-scanner-schema.php): the migration
- [scanner-schema-backup.php](../scripts/scanner-schema-backup.php): backup and digest
- `ScannerSchemaDropIntegrationTest` and `ScannerSchemaBackupExportIntegrationTest`: the
  tests that prove the drop and the round trip on both database engines

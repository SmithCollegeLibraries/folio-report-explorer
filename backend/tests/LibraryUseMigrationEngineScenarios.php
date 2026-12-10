<?php

use app\services\MigrationService;

function libraryUseEngineLedgerSnapshot($db): array
{
    return $db->createCommand('SELECT id, filename, checksum, applied_at, execution_ms FROM schema_migrations ORDER BY id')->queryAll();
}

function libraryUseEngineCheckLedgerRerun($db, string $migrationDir, string $label): void
{
    $filename = '080_library_use_tables.sql';
    $ledgerRow = $db->createCommand('SELECT checksum FROM schema_migrations WHERE filename = :filename', [':filename' => $filename])->queryOne();
    acrlMigrationEngineCheck(is_array($ledgerRow), $label . ' must leave an 080 ledger row.');
    if (is_array($ledgerRow)) {
        acrlMigrationEngineSame(hash('sha256', (string)file_get_contents($migrationDir . '/' . $filename)), $ledgerRow['checksum'], $label . ' must record the current 080 checksum.');
    }
    $before = libraryUseEngineLedgerSnapshot($db);
    $rerun = MigrationService::run($db, $migrationDir, false);
    acrlMigrationEngineSame([], $rerun['applied'], $label . ' rerun must apply no migrations.');
    acrlMigrationEngineSame([], $rerun['baselined'], $label . ' rerun must baseline no migrations.');
    acrlMigrationEngineCheck(in_array($filename, $rerun['skipped'], true), $label . ' rerun must skip 080.');
    acrlMigrationEngineSame($before, libraryUseEngineLedgerSnapshot($db), $label . ' rerun must leave the complete ledger unchanged.');
}

function runLibraryUseMigrationScenarios(
    $admin,
    string $adminDsn,
    string $adminUser,
    string $adminPassword,
    string $prefix,
    string $migrationDir,
    string $temporaryMigrationDir,
    array &$createdDatabases,
    string $runtimeUser,
    string $runtimePassword
): void {
    $scenarioK = $prefix . '_k';
    try {
        list($adminDbK, $dsnK) = acrlMigrationEnginePrepareCurrentSchema($admin, $adminDsn, $adminUser, $adminPassword, $scenarioK, $migrationDir, $temporaryMigrationDir, $createdDatabases, $runtimeUser, $runtimePassword);
        MigrationService::executeMigrationFile($adminDbK, ['filename' => '080_library_use_tables.sql', 'path' => $migrationDir . '/080_library_use_tables.sql']);
        $adminDbK->createCommand('DELETE FROM schema_migrations')->execute();
        $appDbK = acrlMigrationEngineConnection($dsnK, $runtimeUser, $runtimePassword);
        acrlMigrationEngineCheck(acrlMigrationEngineApplied($appDbK, '080_library_use_tables.sql'), 'Scenario (k) must recognize all four complete 080 tables on an empty-ledger database.');
        $dryRunK = MigrationService::run($appDbK, $migrationDir, true);
        acrlMigrationEngineCheck(in_array('080_library_use_tables.sql', $dryRunK['baselined'], true) && !in_array('080_library_use_tables.sql', $dryRunK['applied'], true), 'Scenario (k) dry run must baseline a complete 080 schema.');
        acrlMigrationEngineSame(0, (int)$appDbK->createCommand("SELECT COUNT(*) FROM schema_migrations WHERE filename = '080_library_use_tables.sql'")->queryScalar(), 'Scenario (k) dry run must not record the 080 baseline.');
        $firstRunK = MigrationService::run($appDbK, $migrationDir, false);
        acrlMigrationEngineCheck(in_array('080_library_use_tables.sql', $firstRunK['baselined'], true) && !in_array('080_library_use_tables.sql', $firstRunK['applied'], true), 'Scenario (k) must baseline, not execute, complete 080 tables.');
        libraryUseEngineCheckLedgerRerun($appDbK, $migrationDir, 'Scenario (k)');
    } catch (Throwable $error) {
        acrlMigrationEngineCheck(false, 'Scenario (k) complete-080 baseline checks failed: ' . get_class($error) . ': ' . $error->getMessage());
    }

    $scenarioL = $prefix . '_l';
    try {
        list($adminDbL, $dsnL) = acrlMigrationEnginePrepareCurrentSchema($admin, $adminDsn, $adminUser, $adminPassword, $scenarioL, $migrationDir, $temporaryMigrationDir, $createdDatabases, $runtimeUser, $runtimePassword);
        $statements = MigrationService::splitSqlStatements((string)file_get_contents($migrationDir . '/080_library_use_tables.sql'));
        acrlMigrationEngineRaw($adminDbL, $statements[0]);
        $adminDbL->createCommand('DELETE FROM schema_migrations')->execute();
        $appDbL = acrlMigrationEngineConnection($dsnL, $runtimeUser, $runtimePassword);
        acrlMigrationEngineCheck(!acrlMigrationEngineApplied($appDbL, '080_library_use_tables.sql'), 'Scenario (l) partial 080 tables must not be recognized as complete.');
        $firstRunL = MigrationService::run($appDbL, $migrationDir, false);
        acrlMigrationEngineCheck(in_array('080_library_use_tables.sql', $firstRunL['applied'], true) && acrlMigrationEngineApplied($appDbL, '080_library_use_tables.sql'), 'Scenario (l) must complete a partial 080 schema during rerun recovery.');
        libraryUseEngineCheckLedgerRerun($appDbL, $migrationDir, 'Scenario (l)');
    } catch (Throwable $error) {
        acrlMigrationEngineCheck(false, 'Scenario (l) partial-080 recovery checks failed: ' . get_class($error) . ': ' . $error->getMessage());
    }

    $scenarioM = $prefix . '_m';
    $through079Dir = $temporaryMigrationDir . '/through-079';
    try {
        list($adminDbM, $dsnM) = acrlMigrationEnginePrepareCurrentSchema($admin, $adminDsn, $adminUser, $adminPassword, $scenarioM, $migrationDir, $temporaryMigrationDir, $createdDatabases, $runtimeUser, $runtimePassword);
        if (!is_dir($through079Dir)) mkdir($through079Dir, 0775, true);
        foreach (glob(rtrim($migrationDir, '/') . '/*.sql') ?: [] as $path) {
            if (preg_match('/^(\d+)_/', basename($path), $match) === 1 && (int)$match[1] <= 79) {
                copy($path, $through079Dir . '/' . basename($path));
            }
        }
        MigrationService::run($adminDbM, $through079Dir, false);
        acrlMigrationEngineSame(1, (int)$adminDbM->createCommand("SELECT COUNT(*) FROM schema_migrations WHERE filename = '079_location_reports.sql'")->queryScalar(), 'Scenario (m) must prepare the current schema through migration 079.');
        $adminDbM->createCommand('DELETE FROM schema_migrations')->execute();
        $appDbM = acrlMigrationEngineConnection($dsnM, $runtimeUser, $runtimePassword);
        acrlMigrationEngineCheck(acrlMigrationEngineDatabaseAppearsCurrent($appDbM), 'Scenario (m) current-through-079 schema must qualify for empty-ledger baseline recognition.');
        $dryRunM = MigrationService::run($appDbM, $migrationDir, true);
        acrlMigrationEngineCheck(in_array('080_library_use_tables.sql', $dryRunM['applied'], true) && !in_array('080_library_use_tables.sql', $dryRunM['baselined'], true), 'Scenario (m) missing 080 must be applied, not baselined, after 079.');
        acrlMigrationEngineSame(0, (int)$appDbM->createCommand('SELECT COUNT(*) FROM schema_migrations')->queryScalar(), 'Scenario (m) dry run must not write to the empty ledger.');
        foreach (['library_use_places', 'library_use_sync_settings', 'library_use_imports', 'library_use_counts'] as $table) {
            acrlMigrationEngineCheck($appDbM->schema->getTableSchema($table, true) === null, 'Scenario (m) dry run must not create ' . $table . '.');
        }
        $firstRunM = MigrationService::run($appDbM, $migrationDir, false);
        acrlMigrationEngineSame(['080_library_use_tables.sql'], $firstRunM['applied'], 'Scenario (m) must apply exactly missing 080 after the complete pre-080 schema.');
        libraryUseEngineCheckLedgerRerun($appDbM, $migrationDir, 'Scenario (m)');
    } catch (Throwable $error) {
        acrlMigrationEngineCheck(false, 'Scenario (m) current-through-079 recovery checks failed: ' . get_class($error) . ': ' . $error->getMessage());
    } finally {
        foreach (glob($through079Dir . '/*.sql') ?: [] as $path) @unlink($path);
        @rmdir($through079Dir);
    }

    $scenarioN = $prefix . '_n';
    try {
        list($adminDbN, $dsnN) = acrlMigrationEnginePrepareCurrentSchema($admin, $adminDsn, $adminUser, $adminPassword, $scenarioN, $migrationDir, $temporaryMigrationDir, $createdDatabases, $runtimeUser, $runtimePassword);
        MigrationService::executeMigrationFile($adminDbN, ['filename' => '080_library_use_tables.sql', 'path' => $migrationDir . '/080_library_use_tables.sql']);
        $adminDbN->createCommand('ALTER TABLE library_use_counts MODIFY grain ENUM(\'HOUR\',\'DAY\') NOT NULL')->execute();
        $adminDbN->createCommand('DELETE FROM schema_migrations')->execute();
        $appDbN = acrlMigrationEngineConnection($dsnN, $runtimeUser, $runtimePassword);
        acrlMigrationEngineCheck(!acrlMigrationEngineApplied($appDbN, '080_library_use_tables.sql'), 'Scenario (n) wrong-case ENUM literals must make 080 incomplete.');
        $enumFailed = false;
        try {
            MigrationService::run($appDbN, $migrationDir, false);
        } catch (RuntimeException $error) {
            $enumFailed = $error->getMessage() === 'Migration 080 left the library use schema incomplete.';
        }
        acrlMigrationEngineCheck($enumFailed, 'Scenario (n) executing 080 over wrong-case ENUM literals must fail its schema check.');
        acrlMigrationEngineSame(0, (int)$appDbN->createCommand("SELECT COUNT(*) FROM schema_migrations WHERE filename = '080_library_use_tables.sql'")->queryScalar(), 'Scenario (n) wrong-case ENUM execution must not record 080.');

        $adminDbN->createCommand('ALTER TABLE library_use_counts MODIFY grain ENUM(\'hour\',\'day\') NOT NULL')->execute();
        $adminDbN->createCommand('ALTER TABLE library_use_imports MODIFY error_message VARCHAR(1000) CHARACTER SET ascii NULL')->execute();
        acrlMigrationEngineCheck(!acrlMigrationEngineApplied($appDbN, '080_library_use_tables.sql'), 'Scenario (n) wrong column charset must make 080 incomplete.');
        $charsetFailed = false;
        try {
            MigrationService::run($appDbN, $migrationDir, false);
        } catch (RuntimeException $error) {
            $charsetFailed = $error->getMessage() === 'Migration 080 left the library use schema incomplete.';
        }
        acrlMigrationEngineCheck($charsetFailed, 'Scenario (n) executing 080 over a wrong column charset must fail its schema check.');
        acrlMigrationEngineSame(0, (int)$appDbN->createCommand("SELECT COUNT(*) FROM schema_migrations WHERE filename = '080_library_use_tables.sql'")->queryScalar(), 'Scenario (n) wrong column charset execution must not record 080.');
    } catch (Throwable $error) {
        acrlMigrationEngineCheck(false, 'Scenario (n) malformed-080 checks failed: ' . get_class($error) . ': ' . $error->getMessage());
    }
}

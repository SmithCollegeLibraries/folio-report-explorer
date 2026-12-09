<?php

use app\services\MigrationService;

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
        acrlMigrationEngineSame(1, (int)$appDbK->createCommand("SELECT COUNT(*) FROM schema_migrations WHERE filename = '080_library_use_tables.sql'")->queryScalar(), 'Scenario (k) must record the 080 baseline once.');
        acrlMigrationEngineSame([], MigrationService::run($appDbK, $migrationDir, false)['applied'], 'Scenario (k) second run must be a no-op.');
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
        acrlMigrationEngineSame([], MigrationService::run($appDbL, $migrationDir, false)['applied'], 'Scenario (l) rerun after partial-schema recovery must be a no-op.');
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
        acrlMigrationEngineCheck($appDbM->schema->getTableSchema('library_use_places', true) === null, 'Scenario (m) dry run must not create 080 tables.');
        $firstRunM = MigrationService::run($appDbM, $migrationDir, false);
        acrlMigrationEngineCheck(in_array('080_library_use_tables.sql', $firstRunM['applied'], true) && !in_array('080_library_use_tables.sql', $firstRunM['baselined'], true), 'Scenario (m) must execute missing 080 after the complete pre-080 schema.');
        acrlMigrationEngineSame([], MigrationService::run($appDbM, $migrationDir, false)['applied'], 'Scenario (m) second run must be a no-op.');
    } catch (Throwable $error) {
        acrlMigrationEngineCheck(false, 'Scenario (m) current-through-079 recovery checks failed: ' . get_class($error) . ': ' . $error->getMessage());
    } finally {
        foreach (glob($through079Dir . '/*.sql') ?: [] as $path) @unlink($path);
        @rmdir($through079Dir);
    }
}

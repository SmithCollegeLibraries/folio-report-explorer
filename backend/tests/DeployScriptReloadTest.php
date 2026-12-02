<?php

exec('command -v bash', $bashOutput, $bashStatus);
if ($bashStatus !== 0 || !$bashOutput) {
    fwrite(STDOUT, "Deploy script reload test skipped: bash not found\n");
    exit(0);
}
$bashPath = trim($bashOutput[0]);
$realCksum = null;
exec('command -v cksum', $cksumOutput, $cksumStatus);
if ($cksumStatus !== 0 || !$cksumOutput) {
    fwrite(STDERR, "Required core utility not found: cksum\n");
    exit(1);
}
$realCksum = trim($cksumOutput[0]);
$deployTestRoots = [];

register_shutdown_function(function () use (&$deployTestRoots) {
    foreach ($deployTestRoots as $root) {
        if (!is_dir($root)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($root);
    }
});

function deployScriptTestAssert($condition, $message)
{
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

function deployScriptTestContains($needle, $haystack, $message)
{
    deployScriptTestAssert(strpos($haystack, $needle) !== false, $message);
}

function deployScriptTestExecutable($path, $contents)
{
    file_put_contents($path, $contents);
    chmod($path, 0755);
}

function deployScriptTestPath($name)
{
    exec('command -v ' . escapeshellarg($name), $output, $status);
    if ($status !== 0 || !$output) {
        fwrite(STDERR, "Required safe core utility not found: {$name}\n");
        exit(1);
    }
    return trim($output[0]);
}

function deployScriptTestRun($options)
{
    global $bashPath, $realCksum, $deployTestRoots;
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ops016-deploy-' . bin2hex(random_bytes(6));
    $deployTestRoots[] = $root;
    $stubs = $root . '/stubs';
    $core = $root . '/core';
    foreach ([$root, $stubs, $core, $root . '/backend/config', $root . '/frontend/dist/assets', $root . '/mysql'] as $dir) {
        mkdir($dir, 0700, true);
    }
    $source = file_get_contents(__DIR__ . '/../../deploy.sh');
    file_put_contents($root . '/deploy.sh', $source);
    file_put_contents($root . '/.env', "JWT_SECRET=test\nif [ -n \"\${DEPLOY_SCRIPT_RELOADED:-}\" ]; then echo GUARD_LEAKED; fi\nDEPLOY_SCRIPT_RELOADED=from-env\n");
    file_put_contents($root . '/composer.phar', '');
    file_put_contents($root . '/frontend/dist/index.html', '<html></html>');
    file_put_contents($root . '/frontend/dist/assets/app.js', '');
    foreach (['init.sql', 'seed_reports.sql', 'seed_training_hints.sql', 'seed_saved_queries.sql'] as $seedFile) {
        file_put_contents($root . '/mysql/' . $seedFile, '');
    }
    if (($options['replace'] ?? false) === true) {
        file_put_contents($root . '/deploy.updated', $source . "\nprintf 'RELOAD_MARKER:%s\\n' \"\${1:-}\"\n");
    }

    foreach (['dirname', 'tail', 'cp', 'rm', 'basename', 'ln', 'id', 'find', 'wc', 'tr', 'chmod', 'mkdir', 'grep', 'mv', 'cat'] as $utility) {
        symlink(deployScriptTestPath($utility), $core . '/' . $utility);
    }
    symlink($bashPath, $core . '/bash');

    deployScriptTestExecutable($stubs . '/git', <<<'SH'
#!/bin/bash
printf 'git' >> "$CALL_LOG"
for arg in "$@"; do printf '|%s' "$arg" >> "$CALL_LOG"; done
printf '\n' >> "$CALL_LOG"
if [ "$1" = "pull" ]; then
    case "$GIT_MODE" in
        replace|fail-change) mv "$UPDATED_SCRIPT" "$DEPLOY_ROOT/deploy.sh" ;;
        other) printf 'updated\n' > "$DEPLOY_ROOT/other-file" ;;
    esac
    if [ "$GIT_MODE" = "fail-change" ]; then exit 1; fi
fi
SH
    );
    deployScriptTestExecutable($stubs . '/cksum', <<<'SH'
#!/bin/bash
printf 'cksum' >> "$CALL_LOG"
for arg in "$@"; do printf '|%s' "$arg" >> "$CALL_LOG"; done
printf '\n' >> "$CALL_LOG"
count=0
if [ -f "$STUB_ROOT/cksum-count" ]; then read count < "$STUB_ROOT/cksum-count"; fi
count=$((count + 1))
printf '%s\n' "$count" > "$STUB_ROOT/cksum-count"
if [ "${CKSUM_FAIL_CALL:-0}" = "$count" ]; then exit 1; fi
exec "$REAL_CKSUM" "$@"
SH
    );
    deployScriptTestExecutable($stubs . '/php', <<<'SH'
#!/bin/bash
printf 'php' >> "$CALL_LOG"
for arg in "$@"; do printf '|%s' "$arg" >> "$CALL_LOG"; done
printf '\n' >> "$CALL_LOG"
if [ "${DEPLOY_SCRIPT_RELOADED+x}" = x ]; then printf 'guard-leaked\n' >> "$CALL_LOG"; fi
if [ "$1" = "backend/yii" ] && [ "$2" = "deploy/active-jobs" ]; then exit "${ACTIVE_JOBS_EXIT:-0}"; fi
exit 0
SH
    );
    foreach (['npm', 'npx'] as $stubName) {
        deployScriptTestExecutable($stubs . '/' . $stubName, "#!/bin/bash\nprintf '{$stubName}' >> \"\$CALL_LOG\"\nfor arg in \"\$@\"; do printf '|%s' \"\$arg\" >> \"\$CALL_LOG\"; done\nprintf '\\n' >> \"\$CALL_LOG\"\n");
    }
    deployScriptTestExecutable($stubs . '/mysql', <<<'SH'
#!/bin/bash
printf 'mysql' >> "$CALL_LOG"
for arg in "$@"; do
    case "$arg" in -p*) arg='-p[redacted]' ;; esac
    printf '|%s' "$arg" >> "$CALL_LOG"
done
printf '\n' >> "$CALL_LOG"
if [ "${MYSQL_FAIL_FIRST:-0}" = 1 ]; then exit 1; fi
SH
    );
    deployScriptTestExecutable($stubs . '/hostname', "#!/bin/bash\nprintf 'hostname\\n' >> \"\$CALL_LOG\"\nprintf 'fixture-host\\n'\n");
    deployScriptTestExecutable($stubs . '/sudo', <<<'SH'
#!/bin/bash
printf 'sudo' >> "$CALL_LOG"
for arg in "$@"; do printf '|%s' "$arg" >> "$CALL_LOG"; done
printf '\n' >> "$CALL_LOG"
count=0
if [ -f "$STUB_ROOT/sudo-count" ]; then read count < "$STUB_ROOT/sudo-count"; fi
count=$((count + 1))
printf '%s\n' "$count" > "$STUB_ROOT/sudo-count"
case ",${SUDO_FAIL_CALLS:-}," in *,"$count",*) exit 1 ;; esac
SH
    );
    if (isset($options['sudo_present']) && !$options['sudo_present']) {
        unlink($stubs . '/sudo');
    }

    $env = [
        'PATH' => $stubs . PATH_SEPARATOR . $core,
        'HOME' => $root,
        'LANG' => 'C',
        'CALL_LOG' => $root . '/calls.log',
        'DEPLOY_ROOT' => $root,
        'UPDATED_SCRIPT' => $root . '/deploy.updated',
        'STUB_ROOT' => $root,
        'REAL_CKSUM' => $realCksum,
        'GIT_MODE' => $options['git_mode'] ?? 'other',
        'ACTIVE_JOBS_EXIT' => (string) ($options['active'] ?? 0),
        'SUDO_FAIL_CALLS' => $options['sudo_fail_calls'] ?? '',
        'MYSQL_FAIL_FIRST' => (string) ($options['mysql_fail_first'] ?? 0),
        'CKSUM_FAIL_CALL' => (string) ($options['cksum_fail_call'] ?? 0),
    ];
    if (isset($options['seed_db']) && $options['seed_db']) {
        $env['SEED_DB'] = 'true';
    }
    if (isset($options['initial_guard'])) {
        $env['DEPLOY_SCRIPT_RELOADED'] = $options['initial_guard'];
    }
    $argument = isset($options['argument']) ? ' ' . escapeshellarg($options['argument']) : '';
    $process = proc_open('bash deploy.sh' . $argument, [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes, $root, $env);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    return ['status' => $status, 'output' => $output, 'log' => file_exists($env['CALL_LOG']) ? file_get_contents($env['CALL_LOG']) : ''];
}

function deployScriptTestCalls($log, $prefix)
{
    $count = 0;
    foreach (explode("\n", $log) as $line) {
        if ($line === $prefix || strpos($line, $prefix . '|') === 0) {
            $count++;
        }
    }
    return $count;
}

$changed = deployScriptTestRun([
    'git_mode' => 'replace', 'replace' => true, 'seed_db' => true, 'argument' => 'spaced value',
    'initial_guard' => 'initial-value',
]);
if ($changed['status'] !== 0) {
    fwrite(STDERR, $changed['output'] . "\nCalls:\n" . $changed['log'] . "\n");
}
deployScriptTestAssert($changed['status'] === 0, 'A changed deploy script should complete successfully.');
deployScriptTestAssert(deployScriptTestCalls($changed['log'], 'git|pull|origin|main') === 1, 'A changed script should pull exactly once.');
deployScriptTestAssert(substr_count($changed['output'], 'deploy.sh changed in this pull; restarting it...') === 1, 'The reload message should print once.');
deployScriptTestAssert(substr_count($changed['output'], 'Pulled already; continuing with the updated deploy.sh.') === 1, 'The reloaded script should skip its pull.');
deployScriptTestAssert(substr_count($changed['output'], '=== Folio Report Explorer Deploy ===') === 2, 'A reload should show two banners.');
deployScriptTestAssert(substr_count($changed['output'], 'RELOAD_MARKER:spaced value') === 1, 'The spaced argument should reach the reloaded script.');
deployScriptTestAssert(substr_count($changed['output'], '=== Deploy complete! ===') === 1, 'The changed script should print one footer.');
deployScriptTestAssert(deployScriptTestCalls($changed['log'], 'npm|ci|--ignore-scripts') === 1, 'Later deploy steps should run once after reload.');
deployScriptTestAssert(deployScriptTestCalls($changed['log'], 'php|backend/yii|migration/run') === 1, 'Migrations should run once after reload.');
deployScriptTestAssert(deployScriptTestCalls($changed['log'], 'mysql') === 4, 'SEED_DB should reach the reloaded script.');
deployScriptTestAssert(deployScriptTestCalls($changed['log'], 'sudo|-n|systemctl|restart') === 2, 'An idle deploy should try both worker restarts.');
deployScriptTestAssert(substr_count($changed['output'], '  Restarted ') === 2, 'An idle deploy should report both successful restarts.');
deployScriptTestAssert(deployScriptTestCalls($changed['log'], 'sudo|-n|systemctl|restart|folio-report-explorer-query-worker.service') === 1, 'The query worker should restart with its full unit name.');
deployScriptTestAssert(deployScriptTestCalls($changed['log'], 'sudo|-n|systemctl|restart|folio-report-explorer-export-worker.service') === 1, 'The export worker should restart with its full unit name.');
deployScriptTestAssert(strpos($changed['log'], 'guard-leaked') === false && strpos($changed['output'], 'GUARD_LEAKED') === false, 'The reload guard must stay hidden from .env and child commands.');
deployScriptTestAssert(
    strrpos($changed['log'], 'mysql|') < strpos($changed['log'], 'php|backend/yii|deploy/active-jobs')
        && strpos($changed['log'], 'php|backend/yii|deploy/active-jobs') < strpos($changed['log'], 'sudo|-n|systemctl|restart'),
    'The worker check and restarts must follow the seed step.'
);

$changedWithoutArguments = deployScriptTestRun(['git_mode' => 'replace', 'replace' => true]);
deployScriptTestAssert($changedWithoutArguments['status'] === 0, 'A changed script should reload when no arguments were supplied.');
deployScriptTestAssert(substr_count($changedWithoutArguments['output'], "RELOAD_MARKER:\n") === 1, 'An empty argument list should remain empty after reload.');

$unchanged = deployScriptTestRun(['git_mode' => 'other']);
deployScriptTestAssert($unchanged['status'] === 0, 'An unchanged deploy script should complete successfully.');
deployScriptTestAssert(deployScriptTestCalls($unchanged['log'], 'git|pull|origin|main') === 1, 'An unchanged script should pull once.');
deployScriptTestAssert(strpos($unchanged['output'], 'deploy.sh changed in this pull') === false, 'An unchanged script should not reload.');
deployScriptTestAssert(substr_count($unchanged['output'], '=== Folio Report Explorer Deploy ===') === 1, 'An unchanged script should show one banner.');
deployScriptTestAssert(substr_count($unchanged['output'], '=== Deploy complete! ===') === 1, 'An unchanged script should show one footer.');

$pullFailure = deployScriptTestRun(['git_mode' => 'fail-change']);
deployScriptTestAssert($pullFailure['status'] !== 0, 'A failed pull should stop the deploy.');
deployScriptTestAssert(strpos($pullFailure['output'], 'deploy.sh changed in this pull') === false, 'A failed pull should not trigger a reload.');
deployScriptTestAssert(deployScriptTestCalls($pullFailure['log'], 'php') === 0, 'A failed pull should stop before PHP.');
deployScriptTestAssert(deployScriptTestCalls($pullFailure['log'], 'npm') === 0, 'A failed pull should stop before npm.');
deployScriptTestAssert(deployScriptTestCalls($pullFailure['log'], 'sudo') === 0, 'A failed pull should stop before sudo.');

foreach ([1, 2] as $checksumCall) {
    $checksumFailure = deployScriptTestRun([
        'git_mode' => $checksumCall === 2 ? 'replace' : 'other',
        'replace' => $checksumCall === 2,
        'cksum_fail_call' => $checksumCall,
    ]);
    deployScriptTestAssert($checksumFailure['status'] !== 0, 'A failed deploy checksum should stop the deploy.');
    deployScriptTestAssert(deployScriptTestCalls($checksumFailure['log'], 'git|pull|origin|main') === ($checksumCall === 1 ? 0 : 1), 'A checksum failure should stop at its position around the pull.');
    deployScriptTestAssert(strpos($checksumFailure['output'], 'deploy.sh changed in this pull') === false, 'A checksum failure should not trigger a reload.');
    deployScriptTestAssert(deployScriptTestCalls($checksumFailure['log'], 'php') === 0, 'A checksum failure should stop before PHP.');
}

$seedFailure = deployScriptTestRun(['seed_db' => true, 'mysql_fail_first' => 1]);
deployScriptTestAssert($seedFailure['status'] !== 0, 'A failed seed should stop the deploy.');
deployScriptTestAssert(deployScriptTestCalls($seedFailure['log'], 'php|backend/yii|deploy/active-jobs') === 0, 'A failed seed should stop before the worker check.');
deployScriptTestAssert(deployScriptTestCalls($seedFailure['log'], 'sudo') === 0, 'A failed seed should stop before worker restarts.');

$units = ['folio-report-explorer-query-worker.service', 'folio-report-explorer-export-worker.service'];
$restartCases = [
    ['active' => 0, 'sudo_fail_calls' => '1,2', 'failed_units' => $units, 'calls' => 2],
    ['active' => 0, 'sudo_fail_calls' => '1', 'failed_units' => [$units[0]], 'succeeded_units' => [$units[1]], 'calls' => 2],
    ['active' => 0, 'sudo_present' => false, 'failed_units' => $units, 'calls' => 0],
    ['active' => 1, 'skip' => 'Skipped worker restart: jobs are running', 'calls' => 0],
    ['active' => 2, 'skip' => 'could not check for running jobs; worker restart skipped', 'calls' => 0],
];
foreach ($restartCases as $case) {
    $result = deployScriptTestRun($case);
    deployScriptTestAssert($result['status'] === 0, 'Every worker-check outcome should let deploy complete.');
    deployScriptTestAssert(substr_count($result['output'], '=== Deploy complete! ===') === 1, 'Every worker-check outcome should print the footer once.');
    deployScriptTestAssert(deployScriptTestCalls($result['log'], 'sudo') === $case['calls'], 'Worker restart commands should match the expected count.');
    deployScriptTestContains('Worker processes (systemd), to restart by hand (if step 11 skipped or failed, or after .env changes):', $result['output'], 'The footer should explain manual worker restarts.');
    foreach ($units as $unit) {
        deployScriptTestContains('    sudo systemctl restart ' . $unit, $result['output'], 'The footer should list each full worker unit command.');
        if (in_array($unit, $case['failed_units'] ?? [], true)) {
            deployScriptTestContains('  WARNING: could not restart ' . $unit . '; run: sudo systemctl restart ' . $unit, $result['output'], 'A failed restart should print its exact manual command.');
        }
        if (in_array($unit, $case['succeeded_units'] ?? [], true)) {
            deployScriptTestContains('  Restarted ' . $unit . '.', $result['output'], 'A successful restart should name its unit.');
        }
        if ($case['calls'] > 0) {
            deployScriptTestAssert(deployScriptTestCalls($result['log'], 'sudo|-n|systemctl|restart|' . $unit) === 1, 'Each sudo call should use -n and the full unit name.');
        }
    }
    deployScriptTestAssert(strpos($result['output'], 'sudo systemctl restart folio-report-explorer-query-worker folio-report-explorer-export-worker') === false, 'The footer must not use the combined restart command.');
    if (isset($case['skip'])) {
        deployScriptTestContains($case['skip'], $result['output'], 'An active or unavailable job check should skip worker restarts.');
        deployScriptTestAssert(substr_count($result['output'], '    sudo systemctl restart ') === 4, 'A skipped restart should print both manual commands and both footer commands.');
    }
}

fwrite(STDOUT, "Deploy script reload test passed\n");

<?php

exec('command -v bash', $bashOutput, $bashStatus);
if ($bashStatus !== 0 || !$bashOutput) {
    fwrite(STDOUT, "Deploy script reload test skipped: bash not found\n");
    exit(0);
}
$bashPath = trim($bashOutput[0]);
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
            ($entry->isDir() && !$entry->isLink()) ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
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

function deployScriptTestPath($name)
{
    static $paths = [];
    if (!isset($paths[$name])) {
        exec('command -v ' . escapeshellarg($name), $output, $status);
        if ($status !== 0 || !$output) {
            fwrite(STDERR, "Required safe core utility not found: {$name}\n");
            exit(1);
        }
        $paths[$name] = trim($output[0]);
    }
    return $paths[$name];
}

function deployScriptTestExecutable($path, $contents)
{
    file_put_contents($path, $contents);
    chmod($path, 0755);
}

function deployScriptTestStub($path, $name, $body = '')
{
    deployScriptTestExecutable($path, "#!/bin/bash\nsource \"\$STUB_DIR/log-argv.sh\"\nlog_argv {$name} \"\$@\"\n" . $body);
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
    file_put_contents($root . '/.env', "JWT_SECRET=test\nif [ -n \"\${DEPLOY_SCRIPT_RELOADED:-}\" ]; then echo GUARD_LEAKED; fi\nDEPLOY_SCRIPT_RELOADED=1\n");
    file_put_contents($root . '/composer.phar', '');
    file_put_contents($root . '/frontend/dist/index.html', '<html></html>');
    file_put_contents($root . '/frontend/dist/assets/app.js', '');
    foreach (['init.sql', 'seed_reports.sql', 'seed_training_hints.sql', 'seed_saved_queries.sql'] as $seedFile) {
        file_put_contents($root . '/mysql/' . $seedFile, '');
    }
    if (($options['replace'] ?? false) === true) {
        file_put_contents($root . '/deploy.updated', $source . "\nprintf 'RELOAD_MARKER:%s:%s\\n' \"\$#\" \"\${1:-}\"\n");
    }
    file_put_contents($stubs . '/log-argv.sh', <<<'SH'
log_argv() {
    name="$1"
    shift
    printf '%s' "$name" >> "$CALL_LOG"
    for arg in "$@"; do
        case "$arg" in -p*) arg='-p[redacted]' ;; esac
        printf '|%s' "$arg" >> "$CALL_LOG"
    done
    printf '\n' >> "$CALL_LOG"
}
SH
    );
    foreach (['dirname', 'tail', 'cp', 'rm', 'basename', 'ln', 'id', 'find', 'wc', 'tr', 'chmod', 'mkdir', 'grep', 'mv', 'cat'] as $utility) {
        symlink(deployScriptTestPath($utility), $core . '/' . $utility);
    }
    symlink($bashPath, $core . '/bash');
    deployScriptTestStub($stubs . '/git', 'git', <<<'SH'
if [ "$1" = "pull" ]; then
    count=0
    if [ -f "$STUB_DIR/pull-count" ]; then read count < "$STUB_DIR/pull-count"; fi
    count=$((count + 1))
    printf '%s\n' "$count" > "$STUB_DIR/pull-count"
    if [ "$count" -gt 1 ]; then exit 1; fi
    case "$GIT_MODE" in
        replace|fail-change) mv "$UPDATED_SCRIPT" "$DEPLOY_ROOT/deploy.sh" ;;
        other) printf 'updated\n' > "$DEPLOY_ROOT/other-file" ;;
    esac
    if [ "$GIT_MODE" = "fail-change" ]; then exit 1; fi
fi
SH
    );
    deployScriptTestStub($stubs . '/cksum', 'cksum', <<<'SH'
count=0
if [ -f "$STUB_DIR/cksum-count" ]; then read count < "$STUB_DIR/cksum-count"; fi
count=$((count + 1))
printf '%s\n' "$count" > "$STUB_DIR/cksum-count"
if [ "${CKSUM_FAIL_CALL:-0}" = "$count" ]; then exit 1; fi
exec "$REAL_CKSUM" "$@"
SH
    );
    deployScriptTestStub($stubs . '/php', 'php', <<<'SH'
if [ "$1" = "backend/yii" ] && [ "$2" = "deploy/active-jobs" ]; then
    count=0
    if [ -f "$STUB_DIR/active-count" ]; then read count < "$STUB_DIR/active-count"; fi
    count=$((count + 1))
    printf '%s\n' "$count" > "$STUB_DIR/active-count"
    if [ "$count" -eq 1 ]; then exit "$ACTIVE_JOBS_FIRST"; fi
    exit "$ACTIVE_JOBS_SECOND"
fi
exit 0
SH
    );
    foreach (['npm', 'npx', 'mysql', 'hostname', 'sudo'] as $stubName) {
        $body = '';
        if ($stubName === 'mysql') {
            $body = <<<'SH'
count=0
if [ -f "$STUB_DIR/mysql-count" ]; then read count < "$STUB_DIR/mysql-count"; fi
count=$((count + 1))
printf '%s\n' "$count" > "$STUB_DIR/mysql-count"
if [ "${MYSQL_FAIL_FIRST:-0}" = 1 ] && [ "$count" -eq 1 ]; then exit 1; fi
SH;
        } elseif ($stubName === 'hostname') {
            $body = "printf 'fixture-host\\n'\n";
        } elseif ($stubName === 'sudo') {
            $body = <<<'SH'
count=0
if [ -f "$STUB_DIR/sudo-count" ]; then read count < "$STUB_DIR/sudo-count"; fi
count=$((count + 1))
printf '%s\n' "$count" > "$STUB_DIR/sudo-count"
case ",${SUDO_FAIL_CALLS:-}," in *,"$count",*) exit 1 ;; esac
SH;
        }
        deployScriptTestStub($stubs . '/' . $stubName, $stubName, $body);
    }
    if (isset($options['sudo_present']) && !$options['sudo_present']) {
        unlink($stubs . '/sudo');
    }

    $active = $options['active'] ?? 0;
    $env = [
        'PATH' => $stubs . PATH_SEPARATOR . $core, 'HOME' => $root, 'LANG' => 'C',
        'CALL_LOG' => $root . '/calls.log', 'DEPLOY_ROOT' => $root, 'UPDATED_SCRIPT' => $root . '/deploy.updated',
        'STUB_DIR' => $stubs, 'REAL_CKSUM' => $realCksum, 'GIT_MODE' => $options['git_mode'] ?? 'other',
        'ACTIVE_JOBS_FIRST' => (string) ($options['active_first'] ?? $active),
        'ACTIVE_JOBS_SECOND' => (string) ($options['active_second'] ?? $active),
        'SUDO_FAIL_CALLS' => $options['sudo_fail_calls'] ?? '', 'MYSQL_FAIL_FIRST' => (string) ($options['mysql_fail_first'] ?? 0),
        'CKSUM_FAIL_CALL' => (string) ($options['cksum_fail_call'] ?? 0),
    ];
    if (!empty($options['seed_db'])) {
        $env['SEED_DB'] = 'true';
    }
    if (isset($options['initial_guard'])) {
        $env['DEPLOY_SCRIPT_RELOADED'] = $options['initial_guard'];
    }
    $argument = isset($options['argument']) ? ' ' . escapeshellarg($options['argument']) : '';
    $process = proc_open('bash deploy.sh' . $argument, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    return [
        'status' => $status, 'output' => $output,
        'log' => file_exists($env['CALL_LOG']) ? file_get_contents($env['CALL_LOG']) : '',
        'replacement' => strpos(file_get_contents($root . '/deploy.sh'), 'RELOAD_MARKER:') !== false,
    ];
}

function deployScriptTestCalls($log, $prefix)
{
    $matches = [];
    foreach (explode("\n", $log) as $line) {
        if ($line === $prefix || strpos($line, $prefix . '|') === 0) {
            $matches[] = $line;
        }
    }
    return $matches;
}

function deployScriptTestManualCommands($output, $units)
{
    foreach ($units as $unit) {
        deployScriptTestContains('    sudo systemctl restart ' . $unit . "\n", $output, 'The section should print the complete manual command for ' . $unit . '.');
    }
}

$units = ['folio-report-explorer-query-worker.service', 'folio-report-explorer-export-worker.service'];
$expectedSudo = ['sudo|-n|systemctl|restart|' . $units[0], 'sudo|-n|systemctl|restart|' . $units[1]];
$changed = deployScriptTestRun(['git_mode' => 'replace', 'replace' => true, 'seed_db' => true, 'argument' => 'spaced value']);
deployScriptTestAssert($changed['status'] === 0 && $changed['replacement'], 'A changed script should replace itself and complete.');
deployScriptTestAssert(deployScriptTestCalls($changed['log'], 'git|pull|origin|main') === ['git|pull|origin|main'], 'A changed script should pull exactly once.');
deployScriptTestAssert(substr_count($changed['output'], 'deploy.sh changed in this pull; restarting it...') === 1, 'The reload message should print once.');
deployScriptTestAssert(substr_count($changed['output'], 'Pulled already; continuing with the updated deploy.sh.') === 1, 'The reloaded script should skip its pull.');
deployScriptTestAssert(substr_count($changed['output'], '=== Folio Report Explorer Deploy ===') === 2, 'A reload should show two banners.');
deployScriptTestContains('RELOAD_MARKER:1:spaced value', $changed['output'], 'The spaced argument should reach the reloaded script.');
deployScriptTestAssert(substr_count($changed['output'], '=== Deploy complete! ===') === 1, 'The changed script should print one footer.');
deployScriptTestAssert(deployScriptTestCalls($changed['log'], 'npm|ci|--ignore-scripts') === ['npm|ci|--ignore-scripts'], 'Later deploy steps should run once after reload.');
deployScriptTestAssert(deployScriptTestCalls($changed['log'], 'php|backend/yii|migration/run') === ['php|backend/yii|migration/run'], 'Migrations should run once after reload.');
deployScriptTestAssert(count(deployScriptTestCalls($changed['log'], 'mysql')) === 4, 'SEED_DB should reach the reloaded script.');
deployScriptTestAssert(deployScriptTestCalls($changed['log'], 'sudo') === $expectedSudo, 'Idle workers should get exactly the two sudo commands in order.');
deployScriptTestAssert(strpos($changed['log'], 'guard-leaked') === false && strpos($changed['output'], 'GUARD_LEAKED') === false, 'The reload guard must stay hidden from .env and child commands.');
deployScriptTestAssert(strrpos($changed['log'], 'mysql|') < strpos($changed['log'], 'php|backend/yii|deploy/active-jobs'), 'The job check must follow seeding.');
deployScriptTestAssert(count(deployScriptTestCalls($changed['log'], 'php|backend/yii|deploy/active-jobs')) === 2, 'The job check should run again before the export worker.');
$noArguments = deployScriptTestRun(['git_mode' => 'replace', 'replace' => true]);
deployScriptTestAssert($noArguments['status'] === 0, 'An empty argument list should reload safely.');
deployScriptTestContains('RELOAD_MARKER:0:', $noArguments['output'], 'The reloaded script should receive zero arguments.');
$guarded = deployScriptTestRun(['initial_guard' => 'already-reloaded']);
deployScriptTestAssert($guarded['status'] === 0 && !deployScriptTestCalls($guarded['log'], 'git'), 'Any non-empty reload guard should skip the pull.');
deployScriptTestContains('Pulled already; continuing with the updated deploy.sh.', $guarded['output'], 'A non-empty guard should print the continuation message.');
$unchanged = deployScriptTestRun(['git_mode' => 'other']);
deployScriptTestAssert($unchanged['status'] === 0 && count(deployScriptTestCalls($unchanged['log'], 'git|pull|origin|main')) === 1, 'An unchanged script should pull once and complete.');
deployScriptTestAssert(strpos($unchanged['output'], 'deploy.sh changed in this pull') === false, 'An unchanged script should not reload.');
$pullFailure = deployScriptTestRun(['git_mode' => 'fail-change', 'replace' => true]);
deployScriptTestAssert($pullFailure['replacement'] && $pullFailure['status'] !== 0, 'A failed pull should install the replacement and exit non-zero.');
deployScriptTestAssert(deployScriptTestCalls($pullFailure['log'], 'git|pull|origin|main') === ['git|pull|origin|main'], 'The failed pull should be attempted once.');
deployScriptTestAssert(strpos($pullFailure['output'], 'deploy.sh changed in this pull') === false, 'A failed pull should not trigger a reload.');
foreach (['php', 'npm', 'sudo'] as $command) {
    deployScriptTestAssert(count(deployScriptTestCalls($pullFailure['log'], $command)) === 0, 'A failed pull should stop before ' . $command . '.');
}
foreach ([1, 2] as $checksumCall) {
    $failedChecksum = deployScriptTestRun(['git_mode' => $checksumCall === 2 ? 'replace' : 'other', 'replace' => $checksumCall === 2, 'cksum_fail_call' => $checksumCall]);
    deployScriptTestAssert($failedChecksum['status'] !== 0, 'A failed checksum should stop the deploy.');
    deployScriptTestAssert(count(deployScriptTestCalls($failedChecksum['log'], 'git|pull|origin|main')) === ($checksumCall === 1 ? 0 : 1), 'A checksum failure should stop at its pull position.');
    deployScriptTestAssert(count(deployScriptTestCalls($failedChecksum['log'], 'php')) === 0, 'A checksum failure should stop before PHP.');
}
$seedFailure = deployScriptTestRun(['seed_db' => true, 'mysql_fail_first' => 1]);
deployScriptTestAssert($seedFailure['status'] !== 0 && count(deployScriptTestCalls($seedFailure['log'], 'php|backend/yii|deploy/active-jobs')) === 0, 'A failed seed should stop before the job check.');
$stepStart = '→ Checking active jobs before restarting workers...';
foreach ([
    ['options' => ['active' => 0, 'sudo_fail_calls' => '1,2'], 'failed' => $units],
    ['options' => ['active' => 0, 'sudo_fail_calls' => '1'], 'failed' => [$units[0]], 'succeeded' => [$units[1]]],
    ['options' => ['active' => 0, 'sudo_present' => false], 'failed' => $units, 'sudo' => []],
    ['options' => ['active' => 3], 'skipped' => $units, 'message' => 'jobs are running'],
    ['options' => ['active' => 1], 'checkFailed' => $units, 'message' => 'could not check for running jobs'],
    ['options' => ['active' => 2], 'checkFailed' => $units, 'message' => 'could not check for running jobs'],
    ['options' => ['active_first' => 0, 'active_second' => 3], 'skipped' => [$units[1]], 'sudo' => [$expectedSudo[0]], 'message' => 'jobs are running'],
] as $case) {
    $result = deployScriptTestRun($case['options']);
    deployScriptTestAssert($result['status'] === 0 && substr_count($result['output'], '=== Deploy complete! ===') === 1, 'Worker-check outcomes should finish and print the footer.');
    $stepEnd = strpos($result['output'], '=== Deploy complete! ===');
    $stepOutput = substr($result['output'], strpos($result['output'], $stepStart), $stepEnd - strpos($result['output'], $stepStart));
    $footerStart = strpos($result['output'], '  Worker processes (systemd)');
    $footer = substr($result['output'], $footerStart);
    deployScriptTestManualCommands($footer, $units);
    foreach ($case['skipped'] ?? [] as $unit) {
        deployScriptTestContains($case['message'], $stepOutput, 'An active job should skip the worker restart.');
        deployScriptTestManualCommands($stepOutput, [$unit]);
    }
    foreach ($case['checkFailed'] ?? [] as $unit) {
        deployScriptTestContains($case['message'], $stepOutput, 'A failed job check should skip worker restarts.');
        deployScriptTestManualCommands($stepOutput, [$unit]);
    }
    foreach ($case['failed'] ?? [] as $unit) {
        deployScriptTestContains('WARNING: could not restart ' . $unit . '; run: sudo systemctl restart ' . $unit, $stepOutput, 'A failed restart should print its complete manual command.');
    }
    foreach ($case['succeeded'] ?? [] as $unit) {
        deployScriptTestContains('Restarted ' . $unit . '.', $stepOutput, 'A successful restart should report its unit.');
    }
    $expectedCalls = $case['sudo'] ?? ($case['options']['active'] === 0 ? $expectedSudo : []);
    deployScriptTestAssert(
        deployScriptTestCalls($result['log'], 'sudo') === $expectedCalls,
        'Sudo calls should match the exact expected lines and order. Case: ' . var_export($case['options'], true)
        . ' Actual: ' . var_export(deployScriptTestCalls($result['log'], 'sudo'), true) . ' Log: ' . $result['log']
    );
    deployScriptTestAssert(strpos($result['output'], 'sudo systemctl restart folio-report-explorer-query-worker folio-report-explorer-export-worker') === false, 'The footer must not use the combined command.');
}
fwrite(STDOUT, "Deploy script reload test passed\n");

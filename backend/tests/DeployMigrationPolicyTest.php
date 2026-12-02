<?php

$deployPath = __DIR__ . '/../../deploy.sh';

if (!file_exists($deployPath)) {
    fwrite(STDERR, "deploy.sh is missing at {$deployPath}\n");
    exit(1);
}

$deploy = (string)file_get_contents($deployPath);

function assertDeployPolicyContains(string $needle, string $haystack, string $message): void
{
    if (strpos($haystack, $needle) === false) {
        fwrite(STDERR, $message . "\nMissing text: {$needle}\n");
        exit(1);
    }
}

function assertDeployPolicyNotContains(string $needle, string $haystack, string $message): void
{
    if (strpos($haystack, $needle) !== false) {
        fwrite(STDERR, $message . "\nForbidden text: {$needle}\n");
        exit(1);
    }
}

assertDeployPolicyContains('set -e', $deploy, 'Deploy should run with set -e behavior.');
assertDeployPolicyContains('php backend/yii migration/audit', $deploy, 'Deploy should audit migrations before applying them.');
assertDeployPolicyContains('php backend/yii migration/run', $deploy, 'Deploy should use the ledger-backed migration runner.');
$migrationPosition = strpos($deploy, 'php backend/yii migration/run');
$backfillPosition = strpos($deploy, 'if php backend/yii history-group/backfill-questions; then');
$referencePosition = strpos($deploy, 'if php backend/yii reference-cache/write-json; then');
if ($migrationPosition === false || $backfillPosition === false || $referencePosition === false
    || $migrationPosition >= $backfillPosition || $backfillPosition >= $referencePosition) {
    fwrite(STDERR, "History group backfill should follow migrations and precede the reference cache refresh.\n");
    exit(1);
}
$backfillEnd = strpos($deploy, "\nfi", $backfillPosition);
$backfillStep = $backfillEnd === false ? '' : substr($deploy, $backfillPosition, $backfillEnd - $backfillPosition);
assertDeployPolicyContains('else', $backfillStep, 'History group backfill should be non-fatal.');
assertDeployPolicyContains('Ask AI history backfill finished.', $backfillStep, 'Successful backfill should print its completion message.');
assertDeployPolicyContains(
    'WARNING: Ask AI history backfill did not finish; it is safe to rerun (php backend/yii history-group/backfill-questions).',
    $backfillStep,
    'A failed history group backfill should print its rerun warning.'
);
assertDeployPolicyNotContains('for migration in mysql/migrations/*.sql', $deploy, 'Deploy should not apply migrations with an untracked shell loop.');
assertDeployPolicyNotContains('$MYSQL_CMD < "$migration" 2>/dev/null || true', $deploy, 'Deploy should not mask migration failures.');

fwrite(STDOUT, "Deploy migration policy test passed\n");

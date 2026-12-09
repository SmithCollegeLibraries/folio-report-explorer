<?php

require __DIR__ . '/../vendor/autoload.php';

use app\services\SavedQueryPermissionService;

$cases = [
    ['owner non-global', ['user_id' => '7', 'is_global' => 0], 7, false, true, true],
    ['other user', ['user_id' => 8, 'is_global' => 0], 7, false, false, false],
    ['owner global', ['user_id' => 7, 'is_global' => 1], '7', false, true, false],
    ['ownerless', ['user_id' => null, 'is_global' => 0], 7, false, false, false],
    ['ownerless global', ['user_id' => null, 'is_global' => 1], null, false, false, false],
    ['admin any row', ['user_id' => null, 'is_global' => 1], 7, true, true, true],
    ['missing owner', [], 7, false, false, false],
    ['empty owner', ['user_id' => ''], 7, false, false, false],
    ['zero owner', ['user_id' => 0], 7, false, false, false],
    ['nonnumeric owner', ['user_id' => 'unknown'], 7, false, false, false],
    ['empty caller', ['user_id' => 7], '', false, false, false],
    ['zero caller', ['user_id' => 7], 0, false, false, false],
    ['nonnumeric caller', ['user_id' => 7], 'unknown', false, false, false],
    ['boolean owner is not user one', ['user_id' => true], 1, false, false, false],
    ['boolean caller is not user one', ['user_id' => 1], true, false, false, false],
    ['float owner', ['user_id' => 1.0], 1, false, false, false],
    ['float caller', ['user_id' => 1], 1.0, false, false, false],
    ['zero owner and caller', ['user_id' => 0], 0, false, false, false],
    ['empty owner and zero caller', ['user_id' => ''], 0, false, false, false],
    ['negative owner and caller', ['user_id' => -1], -1, false, false, false],
];

$failed = 0;
foreach ($cases as $case) {
    list($name, $row, $callerId, $isAdmin, $canEdit, $canDelete) = $case;
    $actual = SavedQueryPermissionService::forRow($row, $callerId, $isAdmin);
    if ($actual !== ['canEdit' => $canEdit, 'canDelete' => $canDelete]) {
        fwrite(STDERR, 'FAIL: ' . $name . ' permissions were ' . json_encode($actual) . "\n");
        $failed++;
    }
}

fwrite(STDOUT, 'Saved query permission cases: ' . (count($cases) - $failed) . ' passed, ' . $failed . " failed\n");
exit($failed === 0 ? 0 : 1);

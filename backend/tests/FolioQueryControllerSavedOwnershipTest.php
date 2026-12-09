<?php

$devProbe = in_array('--dev-probe', $_SERVER['argv'] ?? [], true);
defined('YII_ENV') or define('YII_ENV', $devProbe ? 'dev' : 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

use app\controllers\FolioQueryController;
use app\models\SavedQuery;
use app\models\User;
use yii\web\Application;

class SavedOwnershipCountingController extends FolioQueryController
{
    public $adminChecks = 0;

    protected function isPersistedAdministrator(): bool
    {
        $this->adminChecks++;
        return parent::isPersistedAdministrator();
    }
}

function savedOwnershipAssert($condition, $message)
{
    if (!$condition) throw new RuntimeException($message);
}

function savedOwnershipIdentity($id, $role = 'user')
{
    $identity = new User();
    $identity->setAttributes([
        'id' => $id, 'smith_id' => 'test-' . $id, 'username' => 'test-' . $id,
        'email' => 'test-' . $id . '@example.test', 'role' => $role, 'is_approved' => 1,
    ], false);
    Yii::$app->user->setIdentity($identity);
}

function savedOwnershipCall($method, array $arguments = [], array $body = [])
{
    Yii::$app->response->statusCode = 200;
    Yii::$app->response->data = null;
    Yii::$app->request->setBodyParams($body);
    $controller = new FolioQueryController('folio-query', Yii::$app);
    return call_user_func_array([$controller, $method], $arguments);
}

function savedOwnershipAddQuery($userId, $global = 0, $pinned = 0)
{
    Yii::$app->db->createCommand()->insert('saved_queries', [
        'name' => 'Synthetic saved query', 'user_id' => $userId, 'query_definition' => '{}',
        'generated_sql' => 'SELECT 1', 'source' => 'builder', 'is_global' => $global, 'is_pinned' => $pinned,
    ])->execute();
    return (int)Yii::$app->db->getLastInsertID();
}

function savedOwnershipCount($table, $id)
{
    return (int)Yii::$app->db->createCommand('SELECT COUNT(*) FROM ' . $table . ' WHERE id = :id', [':id' => $id])->queryScalar();
}

function savedOwnershipFlags(array $body, $edit, $delete, $message)
{
    savedOwnershipAssert(($body['canEdit'] ?? null) === $edit, $message . ' canEdit mismatch.');
    savedOwnershipAssert(($body['canDelete'] ?? null) === $delete, $message . ' canDelete mismatch.');
}

new Application([
    'id' => 'saved-query-ownership-test', 'basePath' => dirname(__DIR__),
    'components' => [
        'db' => ['class' => yii\db\Connection::class, 'dsn' => 'sqlite::memory:'],
        'request' => ['cookieValidationKey' => 'test-key', 'enableCsrfValidation' => false],
        'response' => ['class' => yii\web\Response::class],
        'user' => ['identityClass' => User::class, 'enableSession' => false],
    ],
]);
Yii::$app->errorHandler->unregister();
$db = Yii::$app->db;
$db->createCommand('CREATE TABLE users (id INTEGER PRIMARY KEY, smith_id TEXT, username TEXT, email TEXT, role TEXT, is_approved INTEGER)')->execute();
$db->createCommand(<<<'SQL'
CREATE TABLE saved_queries (
    id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, user_id INTEGER NULL, description TEXT,
    query_definition TEXT NOT NULL, generated_sql TEXT, source TEXT, nl_prompt TEXT, is_pinned INTEGER DEFAULT 0,
    is_global INTEGER DEFAULT 0, last_job_id TEXT, created_at TEXT, updated_at TEXT
)
SQL
)->execute();
$db->createCommand('CREATE TABLE user_dashboard_prefs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, saved_query_id INTEGER, position INTEGER, hidden INTEGER, display_type TEXT, chart_config TEXT, updated_at TEXT, UNIQUE(user_id, saved_query_id))')->execute();
$db->createCommand('CREATE TABLE dashboard_widget_templates (id INTEGER PRIMARY KEY, widget_type TEXT)')->execute();
$db->createCommand('CREATE TABLE user_dashboard_widgets (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, widget_template_id INTEGER, saved_query_id INTEGER)')->execute();
foreach ([[1, 'user'], [2, 'user'], [3, 'user'], [9, 'admin']] as $user) {
    $db->createCommand()->insert('users', ['id' => $user[0], 'smith_id' => 'test-' . $user[0], 'username' => 'test-' . $user[0], 'email' => 'test-' . $user[0] . '@example.test', 'role' => $user[1], 'is_approved' => 1])->execute();
}

if ($devProbe) {
    savedOwnershipIdentity(1, 'user');
    $other = savedOwnershipAddQuery(2);
    savedOwnershipCall('actionSavedPin', [$other]);
    savedOwnershipAssert(Yii::$app->response->statusCode === 200 && (int)SavedQuery::findOne($other)->is_pinned === 1, 'Dev must let a user pin another user’s row.');
    savedOwnershipFlags(savedOwnershipCall('actionSavedDetail', [$other]), true, true, 'dev');
    $global = savedOwnershipAddQuery(null, 1);
    savedOwnershipCall('actionSavedGlobal', [$global]);
    savedOwnershipAssert((int)SavedQuery::findOne($global)->is_global === 0, 'Dev must toggle a global row.');
    savedOwnershipCall('actionSavedDelete', [$global]);
    savedOwnershipAssert(savedOwnershipCount('saved_queries', $global) === 0, 'Dev must delete an ownerless row.');
    $widgetQuery = savedOwnershipAddQuery(2, 1);
    $db->createCommand()->insert('dashboard_widget_templates', ['id' => 99, 'widget_type' => 'report'])->execute();
    $db->createCommand()->insert('user_dashboard_widgets', ['user_id' => 1, 'widget_template_id' => 99, 'saved_query_id' => $widgetQuery])->execute();
    savedOwnershipCall('actionDashboardWidgetRemove', [99]);
    savedOwnershipAssert(savedOwnershipCount('saved_queries', $widgetQuery) === 0, 'Dev widget removal must delete a global query.');
    savedOwnershipAssert((int)$db->createCommand('SELECT COUNT(*) FROM user_dashboard_widgets WHERE widget_template_id = 99')->queryScalar() === 0, 'Dev widget removal must remove its membership.');
    Yii::$app->user->setIdentity(null);
    $guestQuery = savedOwnershipAddQuery(2);
    savedOwnershipCall('actionSavedPin', [$guestQuery]);
    savedOwnershipAssert((int)SavedQuery::findOne($guestQuery)->is_pinned === 1, 'Dev guest must pin another user’s query.');
    savedOwnershipFlags(savedOwnershipCall('actionSavedDetail', [$guestQuery]), true, true, 'dev guest');
    fwrite(STDOUT, "Saved ownership dev behavior passed\n");
    exit(0);
}

savedOwnershipIdentity(1);
$own = savedOwnershipAddQuery(1);
$other = savedOwnershipAddQuery(2);
$ownGlobal = savedOwnershipAddQuery(1, 1);
$ownerless = savedOwnershipAddQuery(null);
savedOwnershipCall('actionSavedPin', [$own]);
savedOwnershipAssert((int)SavedQuery::findOne($own)->is_pinned === 1, 'Owner pin must toggle the row.');
savedOwnershipFlags(savedOwnershipCall('actionSavedPin', [$ownGlobal]), true, false, 'owner global pin');
savedOwnershipAssert((int)SavedQuery::findOne($ownGlobal)->is_pinned === 1 && (int)SavedQuery::findOne($ownGlobal)->is_global === 1, 'Owner pin on a global row must change only is_pinned.');
savedOwnershipIdentity(2);
$globalDashboard = savedOwnershipCall('actionDashboard');
savedOwnershipAssert(in_array($ownGlobal, array_column($globalDashboard['items'], 'id'), true), 'An owner’s global-row pin must leave it visible to other users.');
savedOwnershipIdentity(1);
$ownerGlobalUnpin = savedOwnershipCall('actionSavedPin', [$ownGlobal]);
savedOwnershipAssert((int)SavedQuery::findOne($ownGlobal)->is_pinned === 0 && (int)SavedQuery::findOne($ownGlobal)->is_global === 1, 'Owner may unpin a global row without changing its global state.');
savedOwnershipFlags($ownerGlobalUnpin, true, false, 'owner global unpin');
savedOwnershipIdentity(2);
$globalDashboardAfterUnpin = savedOwnershipCall('actionDashboard');
savedOwnershipAssert(in_array($ownGlobal, array_column($globalDashboardAfterUnpin['items'], 'id'), true), 'Unpinning a global row must not remove it from other users’ Dashboards.');
savedOwnershipIdentity(1);
foreach ([$other, $ownerless] as $deniedPin) {
    $result = savedOwnershipCall('actionSavedPin', [$deniedPin]);
    savedOwnershipAssert(Yii::$app->response->statusCode === 403 && $result === ['error' => 'Forbidden'], 'Non-owner pin must be forbidden.');
    savedOwnershipAssert((int)SavedQuery::findOne($deniedPin)->is_pinned === 0, 'Denied pin must leave the row unchanged.');
}
$missingPin = savedOwnershipCall('actionSavedPin', [9999]);
savedOwnershipAssert(Yii::$app->response->statusCode === 404 && $missingPin['error'] === 'Saved query not found', 'Missing pin row must return 404 before authorization.');

$deleteOwn = savedOwnershipAddQuery(1);
$deleteOther = savedOwnershipAddQuery(2);
$deleteGlobal = savedOwnershipAddQuery(1, 1);
$deleteOrphan = savedOwnershipAddQuery(null);
savedOwnershipCall('actionSavedDelete', [$deleteOwn]);
savedOwnershipAssert(savedOwnershipCount('saved_queries', $deleteOwn) === 0, 'Owner must delete a non-global row.');
foreach ([$deleteOther, $deleteGlobal, $deleteOrphan] as $deniedDelete) {
    $result = savedOwnershipCall('actionSavedDelete', [$deniedDelete]);
    savedOwnershipAssert(Yii::$app->response->statusCode === 403 && $result === ['error' => 'Forbidden'], 'Denied delete must return 403 Forbidden.');
    savedOwnershipAssert(savedOwnershipCount('saved_queries', $deniedDelete) === 1, 'Denied delete must leave the row unchanged.');
}
$missingDelete = savedOwnershipCall('actionSavedDelete', [9998]);
savedOwnershipAssert(Yii::$app->response->statusCode === 404 && $missingDelete['error'] === 'Saved query not found', 'Missing delete row must return 404 before authorization.');
$race = savedOwnershipAddQuery(1);
$afterFind = function ($event) use ($db, $race) {
    yii\base\Event::off(SavedQuery::class, SavedQuery::EVENT_AFTER_FIND, $event->data['handler']);
    $db->createCommand()->update('saved_queries', ['is_global' => 1], ['id' => $race])->execute();
};
yii\base\Event::on(SavedQuery::class, SavedQuery::EVENT_AFTER_FIND, $afterFind, ['handler' => $afterFind]);
$raceResult = savedOwnershipCall('actionSavedDelete', [$race]);
savedOwnershipAssert(Yii::$app->response->statusCode === 403 && $raceResult['error'] === 'Forbidden' && savedOwnershipCount('saved_queries', $race) === 1, 'A row made global before the delete write must survive.');
$toggleRace = savedOwnershipAddQuery(1);
$interveningPin = function ($event) use ($db, $toggleRace) {
    yii\base\Event::off(SavedQuery::class, SavedQuery::EVENT_AFTER_FIND, $event->data['handler']);
    $db->createCommand()->update('saved_queries', ['is_pinned' => 1], ['id' => $toggleRace, 'user_id' => 1])->execute();
};
yii\base\Event::on(SavedQuery::class, SavedQuery::EVENT_AFTER_FIND, $interveningPin, ['handler' => $interveningPin]);
savedOwnershipCall('actionSavedPin', [$toggleRace]);
savedOwnershipAssert(Yii::$app->response->statusCode === 200 && (int)SavedQuery::findOne($toggleRace)->is_pinned === 0, 'An overlapping same-owner pin toggle must succeed and restore the original value.');
$globalPinRace = savedOwnershipAddQuery(1);
$globalizeAfterFind = function ($event) use ($db, $globalPinRace) {
    yii\base\Event::off(SavedQuery::class, SavedQuery::EVENT_AFTER_FIND, $event->data['handler']);
    $db->createCommand()->update('saved_queries', ['is_global' => 1], ['id' => $globalPinRace])->execute();
};
yii\base\Event::on(SavedQuery::class, SavedQuery::EVENT_AFTER_FIND, $globalizeAfterFind, ['handler' => $globalizeAfterFind]);
$freshPin = savedOwnershipCall('actionSavedPin', [$globalPinRace]);
$storedGlobalPin = $db->createCommand('SELECT is_pinned, is_global FROM saved_queries WHERE id = :id', [':id' => $globalPinRace])->queryOne();
savedOwnershipAssert(Yii::$app->response->statusCode === 200 && $freshPin['is_global'] === true && $freshPin['canEdit'] === true && $freshPin['canDelete'] === false && $freshPin['is_pinned'] === (bool)$storedGlobalPin['is_pinned'] && $freshPin['is_global'] === (bool)$storedGlobalPin['is_global'], 'Pin response must reflect the stored row when it becomes global after lookup.');

$globalForToggle = savedOwnershipAddQuery(2);
$forbiddenGlobal = savedOwnershipCall('actionSavedGlobal', [$globalForToggle]);
savedOwnershipAssert(Yii::$app->response->statusCode === 403 && $forbiddenGlobal === ['error' => 'Forbidden'], 'Regular-user global toggle must be forbidden.');
savedOwnershipAssert((int)SavedQuery::findOne($globalForToggle)->is_global === 0, 'Denied global toggle must leave the row unchanged.');
savedOwnershipIdentity(2);
$ownerGlobalToggle = savedOwnershipCall('actionSavedGlobal', [$globalForToggle]);
savedOwnershipAssert(Yii::$app->response->statusCode === 403 && $ownerGlobalToggle === ['error' => 'Forbidden'], 'A row owner must not toggle global status.');
$forgedTarget = savedOwnershipAddQuery(3);
$forged = new User();
$forged->setAttributes(['id' => 2, 'smith_id' => 'forged', 'username' => 'forged', 'role' => 'admin', 'is_approved' => 1], false);
Yii::$app->user->setIdentity($forged);
$forgedResult = savedOwnershipCall('actionSavedGlobal', [$globalForToggle]);
savedOwnershipAssert(Yii::$app->response->statusCode === 403 && $forgedResult === ['error' => 'Forbidden'], 'In-memory admin role must not authorize global toggle.');
$forgedPin = savedOwnershipCall('actionSavedPin', [$forgedTarget]);
savedOwnershipAssert(Yii::$app->response->statusCode === 403 && $forgedPin === ['error' => 'Forbidden'] && (int)SavedQuery::findOne($forgedTarget)->is_pinned === 0, 'Forged admin must not pin another user’s row.');
$forgedDelete = savedOwnershipCall('actionSavedDelete', [$forgedTarget]);
savedOwnershipAssert(Yii::$app->response->statusCode === 403 && $forgedDelete === ['error' => 'Forbidden'] && savedOwnershipCount('saved_queries', $forgedTarget) === 1, 'Forged admin must not delete another user’s row.');
$forgedGlobalDelete = savedOwnershipCall('actionSavedDelete', [$deleteGlobal]);
savedOwnershipAssert(Yii::$app->response->statusCode === 403 && $forgedGlobalDelete === ['error' => 'Forbidden'] && savedOwnershipCount('saved_queries', $deleteGlobal) === 1, 'Forged admin must not delete a global row.');
savedOwnershipIdentity(9, 'admin');
$adminGlobal = savedOwnershipCall('actionSavedGlobal', [$globalForToggle]);
savedOwnershipAssert((int)$adminGlobal['is_global'] === 1, 'Persisted admin must toggle global status.');
savedOwnershipFlags($adminGlobal, true, true, 'global admin');
savedOwnershipCall('actionSavedPin', [$deleteOther]);
savedOwnershipCall('actionSavedDelete', [$deleteOther]);
savedOwnershipAssert(savedOwnershipCount('saved_queries', $deleteOther) === 0, 'Admin must pin and delete another user’s row.');
savedOwnershipCall('actionSavedPin', [$deleteGlobal]);
savedOwnershipCall('actionSavedDelete', [$deleteGlobal]);
savedOwnershipAssert(savedOwnershipCount('saved_queries', $deleteGlobal) === 0, 'Admin must pin and delete a global row.');
savedOwnershipCall('actionSavedPin', [$deleteOrphan]);
savedOwnershipCall('actionSavedDelete', [$deleteOrphan]);
savedOwnershipAssert(savedOwnershipCount('saved_queries', $deleteOrphan) === 0, 'Admin must pin and delete an ownerless row.');
$rules = (new FolioQueryController('folio-query', Yii::$app))->behaviors()['access']['rules'];
savedOwnershipAssert(in_array('saved-global', $rules[0]['actions'], true), 'saved-global must use the persisted-admin AccessControl rule.');

$db->createCommand('DELETE FROM saved_queries')->execute();
savedOwnershipIdentity(1);
$flagsOwn = savedOwnershipAddQuery(1);
$flagsOther = savedOwnershipAddQuery(2, 0, 1);
$flagsGlobal = savedOwnershipAddQuery(1, 1, 1);
$flagsOrphan = savedOwnershipAddQuery(null, 0, 1);
$list = savedOwnershipCall('actionSavedList');
$byId = [];
foreach ($list as $item) $byId[$item['id']] = $item;
savedOwnershipFlags($byId[$flagsOwn], true, true, 'list owner');
savedOwnershipFlags($byId[$flagsOther], false, false, 'list other');
savedOwnershipFlags($byId[$flagsGlobal], true, false, 'list owner global');
savedOwnershipFlags($byId[$flagsOrphan], false, false, 'list ownerless');
savedOwnershipAssert(!array_key_exists('user_id', $byId[$flagsOwn]), 'Saved-query capability responses must not expose user ids.');
savedOwnershipFlags(savedOwnershipCall('actionSavedDetail', [$flagsOther]), false, false, 'detail other');
savedOwnershipFlags(savedOwnershipCall('actionSavedPin', [$flagsOwn]), true, true, 'pin owner');
foreach (savedOwnershipCall('actionSavedPinned') as $item) {
    if ($item['id'] === $flagsOther) savedOwnershipFlags($item, false, false, 'pinned other');
}
$ordinarySave = savedOwnershipCall('actionSave', [], ['name' => 'New synthetic query', 'queryDefinition' => []]);
savedOwnershipFlags($ordinarySave, true, true, 'save owner');
foreach (['user_id', 'userId', 'ownerId'] as $userIdField) {
    savedOwnershipAssert(!array_key_exists($userIdField, $ordinarySave), 'Ordinary save response must not expose a user id.');
}
foreach ([[$flagsOwn, 0], [$flagsGlobal, 1]] as $pref) {
    $db->createCommand()->insert('user_dashboard_prefs', ['user_id' => 1, 'saved_query_id' => $pref[0], 'position' => 0, 'hidden' => $pref[1], 'display_type' => 'table'])->execute();
}
$dashboard = savedOwnershipCall('actionDashboard');
savedOwnershipAssert(count($dashboard['items']) === 1 && count($dashboard['hidden']) === 1, 'Dashboard hidden flags must remain separated from active items (' . count($dashboard['items']) . '/' . count($dashboard['hidden']) . ').');
savedOwnershipFlags($dashboard['items'][0], true, true, 'dashboard item');
foreach ($dashboard['hidden'] as $item) savedOwnershipFlags($item, $item['id'] === $flagsOwn || $item['id'] === $flagsGlobal, $item['id'] === $flagsOwn, 'dashboard hidden');

savedOwnershipIdentity(1);
$widgetOwned = savedOwnershipAddQuery(1);
$widgetGlobal = savedOwnershipAddQuery(2, 1);
$widgetAdminGlobal = savedOwnershipAddQuery(1, 1);
foreach ([[11, 1, $widgetOwned], [12, 2, $widgetGlobal], [13, 9, $widgetAdminGlobal]] as $widget) {
    $db->createCommand()->insert('dashboard_widget_templates', ['id' => $widget[0], 'widget_type' => 'report'])->execute();
    $db->createCommand()->insert('user_dashboard_widgets', ['user_id' => $widget[1], 'widget_template_id' => $widget[0], 'saved_query_id' => $widget[2]])->execute();
}
savedOwnershipCall('actionDashboardWidgetRemove', [11]);
savedOwnershipAssert(savedOwnershipCount('saved_queries', $widgetOwned) === 0, 'Removing an owned non-global report widget must delete its query.');
savedOwnershipIdentity(2);
savedOwnershipCall('actionDashboardWidgetRemove', [12]);
savedOwnershipAssert(savedOwnershipCount('saved_queries', $widgetGlobal) === 1 && (int)$db->createCommand('SELECT COUNT(*) FROM user_dashboard_widgets WHERE widget_template_id = 12')->queryScalar() === 0, 'Non-admin removal must drop membership and keep a global query (' . savedOwnershipCount('saved_queries', $widgetGlobal) . '/' . $db->createCommand('SELECT COUNT(*) FROM user_dashboard_widgets WHERE widget_template_id = 12')->queryScalar() . ', status ' . Yii::$app->response->statusCode . ').');
$removedPreference = $db->createCommand('SELECT hidden FROM user_dashboard_prefs WHERE user_id = 2 AND saved_query_id = :id', [':id' => $widgetGlobal])->queryAll();
$removerDashboard = savedOwnershipCall('actionDashboard');
savedOwnershipAssert(count($removedPreference) === 1 && (int)$removedPreference[0]['hidden'] === 1 && !in_array($widgetGlobal, array_column($removerDashboard['items'], 'id'), true) && in_array($widgetGlobal, array_column($removerDashboard['hidden'], 'id'), true), 'A first-time remover must receive a hidden preference and see the global query only in hidden items.');
savedOwnershipIdentity(3);
$otherDashboard = savedOwnershipCall('actionDashboard');
savedOwnershipAssert(in_array($widgetGlobal, array_column($otherDashboard['items'], 'id'), true), 'A kept global query must remain on another user’s Dashboard.');
savedOwnershipIdentity(9, 'admin');
savedOwnershipCall('actionDashboardWidgetRemove', [13]);
savedOwnershipAssert(savedOwnershipCount('saved_queries', $widgetAdminGlobal) === 0 && (int)$db->createCommand('SELECT COUNT(*) FROM user_dashboard_widgets WHERE widget_template_id = 13')->queryScalar() === 0, 'Admin removal must delete a foreign global query and its membership.');

$lookupCounts = [];
foreach ([1, 30] as $rowCount) {
    for ($i = 0; $i < $rowCount; $i++) savedOwnershipAddQuery(1);
    savedOwnershipIdentity(9, 'admin');
    $controller = new SavedOwnershipCountingController('folio-query', Yii::$app);
    $controller->actionSavedList();
    $lookupCounts[] = $controller->adminChecks;
}
savedOwnershipAssert($lookupCounts === [1, 1], 'Persisted-admin lookup count must stay one as saved rows grow.');

$devOutput = [];
$devExit = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --dev-probe 2>&1', $devOutput, $devExit);
savedOwnershipAssert($devExit === 0, 'Dev behavior subprocess failed: ' . implode("\n", $devOutput));
fwrite(STDOUT, "Saved query ownership controller cases passed; admin lookups: " . implode(', ', $lookupCounts) . "; dev probe passed\n");

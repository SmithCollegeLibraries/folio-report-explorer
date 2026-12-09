<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

use app\controllers\FolioQueryController;
use app\models\SavedQuery;
use app\models\User;
use yii\filters\AccessControl;
use yii\web\Application;

class SavedOwnershipRound1Controller extends FolioQueryController
{
    public $adminChecks = 0;
    public $failAdminLookupOnce = false;

    protected function isPersistedAdministrator(): bool
    {
        $this->adminChecks++;
        if ($this->failAdminLookupOnce) {
            $this->failAdminLookupOnce = false;
            throw new RuntimeException('synthetic stored-role lookup failure');
        }
        return parent::isPersistedAdministrator();
    }
}

class SavedOwnershipRound1BareController extends SavedOwnershipRound1Controller
{
    public function behaviors()
    {
        return [];
    }
}

function savedRound1Assert($condition, $message)
{
    if (!$condition) throw new RuntimeException($message);
}

function savedRound1NoUserIds($value)
{
    foreach ((array)$value as $key => $item) {
        savedRound1Assert(!in_array($key, ['user_id', 'userId', 'ownerId'], true), 'Formatted result exposed a user id.');
        if (is_array($item)) savedRound1NoUserIds($item);
    }
}

function savedRound1Flags(array $body, $canEdit, $canDelete, $label)
{
    savedRound1Assert(($body['canEdit'] ?? null) === $canEdit, $label . ' canEdit mismatch.');
    savedRound1Assert(($body['canDelete'] ?? null) === $canDelete, $label . ' canDelete mismatch.');
    savedRound1NoUserIds($body);
}

function savedRound1Identity($id)
{
    Yii::$app->user->setIdentity($id === null ? null : User::findOne($id));
}

function savedRound1Query($ownerId, $global = 0, $pinned = 0)
{
    Yii::$app->db->createCommand()->insert('saved_queries', [
        'name' => 'Round one synthetic query', 'user_id' => $ownerId, 'query_definition' => '{}',
        'generated_sql' => 'SELECT 1', 'source' => 'builder', 'is_global' => $global, 'is_pinned' => $pinned,
    ])->execute();
    return (int)Yii::$app->db->getLastInsertID();
}

function savedRound1Count($sql, array $params = [])
{
    return (int)Yii::$app->db->createCommand($sql, $params)->queryScalar();
}

function savedRound1Call($controller, $method, array $arguments = [])
{
    Yii::$app->response->statusCode = 200;
    Yii::$app->response->data = null;
    $result = call_user_func_array([$controller, $method], $arguments);
    savedRound1NoUserIds($result);
    return $result;
}

function savedRound1Find(array $items, $id)
{
    foreach ($items as $item) if ((int)$item['id'] === (int)$id) return $item;
    return null;
}

function savedRound1Filter(SavedOwnershipRound1Controller $controller)
{
    $config = $controller->behaviors()['access'];
    unset($config['class']);
    return new AccessControl($config);
}

new Application([
    'id' => 'saved-query-ownership-round-one-test', 'basePath' => dirname(__DIR__),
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
$db->createCommand('CREATE TABLE saved_queries (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, user_id INTEGER NULL, description TEXT, query_definition TEXT NOT NULL, generated_sql TEXT, source TEXT, nl_prompt TEXT, is_pinned INTEGER DEFAULT 0, is_global INTEGER NULL DEFAULT 0, last_job_id TEXT, created_at TEXT, updated_at TEXT)')->execute();
$db->createCommand('CREATE TABLE user_dashboard_prefs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, saved_query_id INTEGER, position INTEGER DEFAULT 0, hidden INTEGER DEFAULT 0, display_type TEXT, chart_config TEXT, updated_at TEXT, UNIQUE(user_id, saved_query_id))')->execute();
$db->createCommand('CREATE TABLE dashboard_widget_templates (id INTEGER PRIMARY KEY, widget_type TEXT)')->execute();
$db->createCommand('CREATE TABLE user_dashboard_widgets (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, widget_template_id INTEGER, saved_query_id INTEGER)')->execute();
foreach ([[1, 'user'], [2, 'user'], [3, 'user'], [9, 'admin']] as $row) {
    $db->createCommand()->insert('users', ['id' => $row[0], 'smith_id' => 'round-' . $row[0], 'username' => 'round-' . $row[0], 'email' => 'round-' . $row[0] . '@example.test', 'role' => $row[1], 'is_approved' => 1])->execute();
}

// NULL global state is editable/deletable for its owner and the guarded write agrees.
$nullGlobal = savedRound1Query(1, null);
savedRound1Identity(1);
savedRound1Flags(savedRound1Call(new FolioQueryController('folio-query', Yii::$app), 'actionSavedDetail', [$nullGlobal]), true, true, 'owned NULL global');
$nullDelete = savedRound1Call(new FolioQueryController('folio-query', Yii::$app), 'actionSavedDelete', [$nullGlobal]);
savedRound1Assert(Yii::$app->response->statusCode === 200 && savedRound1Count('SELECT COUNT(*) FROM saved_queries WHERE id = :id', [':id' => $nullGlobal]) === 0, 'Owned row with NULL is_global must delete.');

// The owner predicate is also required at the write, after the lookup has returned.
$ownershipRace = savedRound1Query(1);
$raceHandler = function ($event) use ($db, $ownershipRace) {
    yii\base\Event::off(SavedQuery::class, SavedQuery::EVENT_AFTER_FIND, $event->data['handler']);
    $db->createCommand()->update('saved_queries', ['user_id' => 2], ['id' => $ownershipRace])->execute();
};
yii\base\Event::on(SavedQuery::class, SavedQuery::EVENT_AFTER_FIND, $raceHandler, ['handler' => $raceHandler]);
$ownershipRaceResult = savedRound1Call(new FolioQueryController('folio-query', Yii::$app), 'actionSavedDelete', [$ownershipRace]);
$raceRow = SavedQuery::findOne($ownershipRace);
savedRound1Assert(Yii::$app->response->statusCode === 403 && $ownershipRaceResult === ['error' => 'Forbidden'] && (int)$raceRow->user_id === 2 && empty($raceRow->is_global), 'A row transferred after lookup must survive the old owner’s delete.');

// A non-admin pin must still belong to the caller when its conditional write runs.
$pinRace = savedRound1Query(1);
$pinRaceHandler = function ($event) use ($db, $pinRace) {
    yii\base\Event::off(SavedQuery::class, SavedQuery::EVENT_AFTER_FIND, $event->data['handler']);
    $db->createCommand()->update('saved_queries', ['user_id' => null], ['id' => $pinRace])->execute();
};
yii\base\Event::on(SavedQuery::class, SavedQuery::EVENT_AFTER_FIND, $pinRaceHandler, ['handler' => $pinRaceHandler]);
$pinRaceResult = savedRound1Call(new FolioQueryController('folio-query', Yii::$app), 'actionSavedPin', [$pinRace]);
$pinRaceRow = $db->createCommand('SELECT user_id, is_pinned FROM saved_queries WHERE id = :id', [':id' => $pinRace])->queryOne();
savedRound1Assert(Yii::$app->response->statusCode === 403 && $pinRaceResult === ['error' => 'Forbidden'] && $pinRaceRow['user_id'] === null && (int)$pinRaceRow['is_pinned'] === 0, 'A row made ownerless after lookup must not be pinned by its former owner.');

// One reused controller must refresh context on dispatched calls and cache-key changes.
$foreign = savedRound1Query(3);
$secondUserRow = savedRound1Query(2);
$orphan = savedRound1Query(null);
$dispatch = new SavedOwnershipRound1BareController('folio-query', Yii::$app);
Yii::$app->user->setIdentity(User::findOne(9));
$adminDetail = $dispatch->runAction('saved-detail', ['id' => $foreign]);
savedRound1Flags($adminDetail, true, true, 'dispatch admin');
savedRound1Identity(1);
$regularDirectDetail = savedRound1Call($dispatch, 'actionSavedDetail', [$foreign]);
savedRound1Flags($regularDirectDetail, false, false, 'direct regular user after admin dispatch');
$regularPin = savedRound1Call($dispatch, 'actionSavedPin', [$foreign]);
savedRound1Assert(Yii::$app->response->statusCode === 403 && $regularPin === ['error' => 'Forbidden'] && (int)SavedQuery::findOne($foreign)->is_pinned === 0, 'Regular user after admin dispatch must be denied a foreign pin.');

// Reusing the same identity object must observe a stored-role revocation after the next dispatch reset.
$revokedIdentity = User::findOne(9);
Yii::$app->user->setIdentity($revokedIdentity);
Yii::$app->response->statusCode = 200;
savedRound1Flags($dispatch->runAction('saved-detail', ['id' => $foreign]), true, true, 'stored admin before revocation');
$db->createCommand()->update('users', ['role' => 'user'], ['id' => 9])->execute();
Yii::$app->response->statusCode = 200;
savedRound1Flags($dispatch->runAction('saved-detail', ['id' => $foreign]), false, false, 'same identity after stored-role revocation');
$db->createCommand()->update('users', ['role' => 'admin'], ['id' => 9])->execute();

savedRound1Identity(2);
Yii::$app->response->statusCode = 200;
$secondPin = $dispatch->runAction('saved-pin', ['id' => $secondUserRow]);
savedRound1Assert(Yii::$app->response->statusCode === 200 && (int)SavedQuery::findOne($secondUserRow)->is_pinned === 1, 'Second user must receive their own context.');
savedRound1Flags($secondPin, true, true, 'dispatch second user');
savedRound1Identity(null);
Yii::$app->response->statusCode = 200;
savedRound1Flags($dispatch->runAction('saved-detail', ['id' => $orphan]), false, false, 'dispatch guest');

$mutableIdentity = new User();
$mutableIdentity->setAttributes(['id' => 9, 'smith_id' => 'mutable', 'username' => 'mutable', 'role' => 'admin', 'is_approved' => 1], false);
Yii::$app->user->setIdentity($mutableIdentity);
$manualContext = new SavedOwnershipRound1BareController('folio-query', Yii::$app);
savedRound1Flags(savedRound1Call($manualContext, 'actionSavedDetail', [$foreign]), true, true, 'cached admin');
$mutableIdentity->id = 1;
savedRound1Flags(savedRound1Call($manualContext, 'actionSavedDetail', [$foreign]), false, false, 'same identity new id');
Yii::$app->user->setIdentity(null);
savedRound1Flags(savedRound1Call($manualContext, 'actionSavedDetail', [$orphan]), false, false, 'same controller guest');

$retryContext = new SavedOwnershipRound1Controller('folio-query', Yii::$app);
savedRound1Identity(9);
savedRound1Flags(savedRound1Call($retryContext, 'actionSavedDetail', [$foreign]), true, true, 'lookup-retry prior admin');
savedRound1Identity(1);
$retryContext->failAdminLookupOnce = true;
$lookupFailed = false;
try {
    $retryContext->actionSavedDetail($foreign);
} catch (RuntimeException $error) {
    $lookupFailed = $error->getMessage() === 'synthetic stored-role lookup failure';
}
savedRound1Assert($lookupFailed, 'The stored-role lookup must fail once during the caller change.');
savedRound1Flags(savedRound1Call($retryContext, 'actionSavedDetail', [$foreign]), false, false, 'lookup retry regular user');

// The real AccessControl filter must deny regular and forged admins, then allow a stored admin.
$globalToggle = savedRound1Query(2);
$filterController = new SavedOwnershipRound1Controller('folio-query', Yii::$app);
$filter = savedRound1Filter($filterController);
foreach ([User::findOne(1), (function () {
    $user = new User();
    $user->setAttributes(['id' => 1, 'smith_id' => 'forged', 'username' => 'forged', 'role' => 'admin', 'is_approved' => 1], false);
    return $user;
})()] as $identity) {
    Yii::$app->user->setIdentity($identity);
    Yii::$app->response->statusCode = 200;
    Yii::$app->response->data = null;
    $allowed = $filter->beforeAction($filterController->createAction('saved-global'));
    savedRound1Assert($allowed === false && Yii::$app->response->statusCode === 403 && Yii::$app->response->data === ['error' => 'Forbidden'], 'Regular and forged admins must fail the saved-global AccessControl filter.');
}
savedRound1Identity(9);
$checksBeforeAdmin = $filterController->adminChecks;
savedRound1Assert($filter->beforeAction($filterController->createAction('saved-global')) === true, 'Stored admin must pass the saved-global AccessControl filter.');
$globalResponse = savedRound1Call($filterController, 'actionSavedGlobal', [$globalToggle]);
savedRound1Flags($globalResponse, true, true, 'saved-global admin');
savedRound1Assert($filterController->adminChecks === $checksBeforeAdmin + 1, 'AccessControl and the action must share one stored-admin lookup.');

// Admin pin authorization must mutate rows before the tests delete them.
foreach ([savedRound1Query(2), savedRound1Query(2, 1), savedRound1Query(null)] as $adminPinId) {
    $label = $adminPinId;
    $pinned = savedRound1Call($filterController, 'actionSavedPin', [$adminPinId]);
    savedRound1Assert(Yii::$app->response->statusCode === 200 && (int)SavedQuery::findOne($adminPinId)->is_pinned === 1, 'Admin pin must persist before delete.');
    savedRound1Flags($pinned, true, true, 'admin pin ' . $label);
    savedRound1Call($filterController, 'actionSavedDelete', [$adminPinId]);
    savedRound1Assert(savedRound1Count('SELECT COUNT(*) FROM saved_queries WHERE id = :id', [':id' => $adminPinId]) === 0, 'Admin must delete the row after pinning.');
}

// Forged admin ownership cases and formatted flags stay based on the stored role.
$forgedOwnedGlobal = savedRound1Query(1, 1);
$forgedOwnerless = savedRound1Query(null);
$forgedIdentity = new User();
$forgedIdentity->setAttributes(['id' => 1, 'smith_id' => 'forged-again', 'username' => 'forged-again', 'role' => 'admin', 'is_approved' => 1], false);
Yii::$app->user->setIdentity($forgedIdentity);
foreach (['actionSavedPin', 'actionSavedDelete'] as $method) {
    $result = savedRound1Call(new FolioQueryController('folio-query', Yii::$app), $method, [$forgedOwnerless]);
    savedRound1Assert(Yii::$app->response->statusCode === 403 && $result === ['error' => 'Forbidden'], 'Forged admin must be denied ownerless pin and delete.');
}
$forgedGlobalDelete = savedRound1Call(new FolioQueryController('folio-query', Yii::$app), 'actionSavedDelete', [$forgedOwnedGlobal]);
savedRound1Assert(Yii::$app->response->statusCode === 403 && savedRound1Count('SELECT COUNT(*) FROM saved_queries WHERE id = :id', [':id' => $forgedOwnedGlobal]) === 1, 'Forged owner must not delete its global row.');
$forgedList = savedRound1Call(new FolioQueryController('folio-query', Yii::$app), 'actionSavedList');
savedRound1Flags(savedRound1Find($forgedList, $forgedOwnerless), false, false, 'forged list ownerless');
savedRound1Flags(savedRound1Call(new FolioQueryController('folio-query', Yii::$app), 'actionSavedDetail', [$forgedOwnerless]), false, false, 'forged detail ownerless');

// Pinned, active/hidden Dashboard, and admin Dashboard projections all retain exact capabilities.
$pinnedForeign = savedRound1Query(2, 0, 1);
$globalForeign = savedRound1Query(2, 1);
$pinnedList = savedRound1Call(new FolioQueryController('folio-query', Yii::$app), 'actionSavedPinned');
$pinnedItem = savedRound1Find($pinnedList, $pinnedForeign);
savedRound1Assert($pinnedItem !== null, 'Pinned endpoint must contain the expected pinned row.');
savedRound1Flags($pinnedItem, false, false, 'pinned foreign row');
savedRound1Identity(1);
$removeWidgetQuery = savedRound1Query(1);
$foreignNonGlobalWidgetQuery = savedRound1Query(3);
$survivingWidgetQuery = savedRound1Query(2, 1);
$adminWidgetQuery = savedRound1Query(9, 1);
foreach ([[21, 1, $removeWidgetQuery], [24, 1, $foreignNonGlobalWidgetQuery], [22, 2, $survivingWidgetQuery], [23, 9, $adminWidgetQuery]] as $widget) {
    $db->createCommand()->insert('dashboard_widget_templates', ['id' => $widget[0], 'widget_type' => 'report'])->execute();
    $db->createCommand()->insert('user_dashboard_widgets', ['user_id' => $widget[1], 'widget_template_id' => $widget[0], 'saved_query_id' => $widget[2]])->execute();
}
savedRound1Call(new FolioQueryController('folio-query', Yii::$app), 'actionDashboardWidgetRemove', [21]);
savedRound1Assert(savedRound1Count('SELECT COUNT(*) FROM saved_queries WHERE id = :id', [':id' => $removeWidgetQuery]) === 0 && savedRound1Count('SELECT COUNT(*) FROM user_dashboard_widgets WHERE widget_template_id = 21') === 0, 'Owned widget removal must delete its row and membership.');
$foreignWidgetRemoval = savedRound1Call(new FolioQueryController('folio-query', Yii::$app), 'actionDashboardWidgetRemove', [24]);
$foreignWidgetRow = $db->createCommand('SELECT user_id FROM saved_queries WHERE id = :id', [':id' => $foreignNonGlobalWidgetQuery])->queryOne();
savedRound1Assert(Yii::$app->response->statusCode === 200 && $foreignWidgetRemoval === ['status' => 'removed'] && $foreignWidgetRow !== false && (int)$foreignWidgetRow['user_id'] === 3 && savedRound1Count('SELECT COUNT(*) FROM user_dashboard_widgets WHERE widget_template_id = 24') === 0, 'A regular user may remove their membership without deleting another user’s non-global query.');
savedRound1Identity(2);
$db->createCommand()->insert('user_dashboard_prefs', [
    'user_id' => 2, 'saved_query_id' => $survivingWidgetQuery, 'position' => 250,
    'hidden' => 0, 'display_type' => 'bar', 'chart_config' => '{"series":"amount"}',
])->execute();
savedRound1Call(new FolioQueryController('folio-query', Yii::$app), 'actionDashboardWidgetRemove', [22]);
savedRound1Assert(savedRound1Count('SELECT COUNT(*) FROM saved_queries WHERE id = :id', [':id' => $survivingWidgetQuery]) === 1 && savedRound1Count('SELECT COUNT(*) FROM user_dashboard_widgets WHERE widget_template_id = 22') === 0, 'Global widget removal must preserve the query and remove membership.');
$savedPreference = $db->createCommand('SELECT * FROM user_dashboard_prefs WHERE user_id = 2 AND saved_query_id = :id', [':id' => $survivingWidgetQuery])->queryAll();
savedRound1Assert(count($savedPreference) === 1 && (int)$savedPreference[0]['hidden'] === 1 && (int)$savedPreference[0]['position'] === 250 && $savedPreference[0]['display_type'] === 'bar' && $savedPreference[0]['chart_config'] === '{"series":"amount"}', 'Widget removal must update an existing preference without changing its display settings.');
$removerDashboard = savedRound1Call(new FolioQueryController('folio-query', Yii::$app), 'actionDashboard');
savedRound1Assert(savedRound1Find($removerDashboard['items'], $survivingWidgetQuery) === null && savedRound1Find($removerDashboard['hidden'], $survivingWidgetQuery) !== null, 'Global widget removal must hide the surviving query only for the remover.');
savedRound1Flags(savedRound1Find($removerDashboard['hidden'], $survivingWidgetQuery), true, false, 'remover hidden global item');
savedRound1Identity(3);
$otherDashboard = savedRound1Call(new FolioQueryController('folio-query', Yii::$app), 'actionDashboard');
savedRound1Flags(savedRound1Find($otherDashboard['items'], $survivingWidgetQuery), false, false, 'other user global item');
savedRound1Identity(9);
$adminDashboard = savedRound1Call(new FolioQueryController('folio-query', Yii::$app), 'actionDashboard');
savedRound1Flags(savedRound1Find($adminDashboard['items'], $survivingWidgetQuery), true, true, 'admin global item');
savedRound1Call(new FolioQueryController('folio-query', Yii::$app), 'actionDashboardWidgetRemove', [23]);
savedRound1Assert(savedRound1Count('SELECT COUNT(*) FROM saved_queries WHERE id = :id', [':id' => $adminWidgetQuery]) === 0 && savedRound1Count('SELECT COUNT(*) FROM user_dashboard_widgets WHERE widget_template_id = 23') === 0, 'Admin-owned global widget removal must delete both row and membership.');

fwrite(STDOUT, "Saved query ownership fix round 1 cases passed\n");

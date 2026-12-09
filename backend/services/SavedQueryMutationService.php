<?php

namespace app\services;

use Yii;
use app\models\SavedQuery;
use yii\db\Expression;

/** Writes permission-checked saved-query changes and per-user dashboard preferences. */
class SavedQueryMutationService
{
    public static function deleteIfAllowed(SavedQuery $query, array $permissionContext)
    {
        $permissions = SavedQueryPermissionService::forRow(
            $query->getAttributes(),
            $permissionContext['userId'],
            $permissionContext['isAdmin']
        );
        if (!$permissions['canDelete']) return false;
        if ($permissionContext['isAdmin']) { $query->delete(); return true; }
        return Yii::$app->db->createCommand(
            'DELETE FROM saved_queries WHERE id = :id AND user_id = :uid AND COALESCE(is_global, 0) = 0',
            [':id' => (int)$query->id, ':uid' => (int)$permissionContext['userId']]
        )->execute() > 0;
    }

    public static function removeWidgetQuery(SavedQuery $query, array $permissionContext)
    {
        if (self::deleteIfAllowed($query, $permissionContext)) return;
        if (SavedQuery::findOne((int)$query->id)) {
            Yii::$app->db->createCommand()->upsert('user_dashboard_prefs', [
                'user_id' => (int)$permissionContext['userId'],
                'saved_query_id' => (int)$query->id,
                'hidden' => 1,
            ], ['hidden' => 1, 'updated_at' => new Expression('CURRENT_TIMESTAMP')])->execute();
        }
    }
}

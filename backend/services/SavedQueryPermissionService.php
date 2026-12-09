<?php

namespace app\services;

/** Pure ownership rules for saved-query pin and delete capabilities. */
class SavedQueryPermissionService
{
    public static function forRow(array $row, $callerId, bool $isAdmin): array
    {
        $isOwner = $callerId !== null
            && isset($row['user_id'])
            && (int)$row['user_id'] === (int)$callerId;

        return [
            'canEdit' => $isAdmin || $isOwner,
            'canDelete' => $isAdmin || ($isOwner && empty($row['is_global'])),
        ];
    }
}

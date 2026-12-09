<?php

namespace app\services;

/** Pure ownership rules for saved-query pin and delete capabilities. */
class SavedQueryPermissionService
{
    public static function forRow(array $row, $callerId, bool $isAdmin): array
    {
        $ownerId = filter_var($row['user_id'] ?? null, FILTER_VALIDATE_INT);
        $callerId = filter_var($callerId, FILTER_VALIDATE_INT);
        $isOwner = $ownerId !== false && $ownerId > 0
            && $callerId !== false && $callerId > 0
            && $ownerId === $callerId;

        return [
            'canEdit' => $isAdmin || $isOwner,
            'canDelete' => $isAdmin || ($isOwner && empty($row['is_global'])),
        ];
    }
}

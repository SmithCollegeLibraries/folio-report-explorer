<?php

namespace app\services;

/** Pure ownership rules for saved-query pin and delete capabilities. */
class SavedQueryPermissionService
{
    public static function forRow(array $row, $callerId, bool $isAdmin): array
    {
        $rawOwnerId = $row['user_id'] ?? null;
        $ownerId = is_int($rawOwnerId) || is_string($rawOwnerId)
            ? filter_var($rawOwnerId, FILTER_VALIDATE_INT)
            : false;
        $callerId = is_int($callerId) || is_string($callerId)
            ? filter_var($callerId, FILTER_VALIDATE_INT)
            : false;
        $isOwner = $ownerId !== false && $ownerId > 0
            && $callerId !== false && $callerId > 0
            && $ownerId === $callerId;

        return [
            'canEdit' => $isAdmin || $isOwner,
            'canDelete' => $isAdmin || ($isOwner && empty($row['is_global'])),
        ];
    }
}

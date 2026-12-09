<?php

namespace app\services;

use Yii;

class LibraryUseImportLog
{
    private $db;

    public function __construct($db = null)
    {
        $this->db = $db;
    }

    public function start(
        string $source,
        string $placeKey,
        string $kind,
        string $rangeStart,
        string $rangeEnd,
        ?int $userId = null
    ): int {
        $db = $this->db ?: Yii::$app->db;
        $db->createCommand()->insert('library_use_imports', [
            'source' => $source, 'place_key' => $placeKey, 'kind' => $kind,
            'range_start' => $rangeStart, 'range_end' => $rangeEnd,
            'started_by_user_id' => $userId,
            'started_at' => date('Y-m-d H:i:s'),
        ])->execute();
        return (int)$db->getLastInsertID();
    }

    public function finishOk(int $id, int $rows): void
    {
        $this->db()->createCommand()->update('library_use_imports', [
            'status' => 'ok', 'rows_written' => $rows, 'finished_at' => date('Y-m-d H:i:s'),
        ], ['id' => $id])->execute();
    }

    public function finishFailed(int $id, $message): void
    {
        $message = ApiKeyRedactor::redact($message);
        $message = preg_replace('/Authorization\s*:\s*[^\r\n]*/i', 'Authorization: [REDACTED]', $message);
        $message = preg_replace('/\bBearer\s+(?:<[^>]*>|[A-Za-z0-9._~+\/-]+)/i', 'Bearer [REDACTED]', $message);
        $this->db()->createCommand()->update('library_use_imports', [
            'status' => 'failed', 'error_message' => substr($message, 0, 1000),
            'finished_at' => date('Y-m-d H:i:s'),
        ], ['id' => $id])->execute();
    }

    private function db()
    {
        return $this->db ?: Yii::$app->db;
    }
}

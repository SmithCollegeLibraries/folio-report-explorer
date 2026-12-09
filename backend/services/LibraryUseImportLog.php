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
            'started_at' => $this->timestamp(),
        ])->execute();
        return (int)$db->getLastInsertID();
    }

    public function finishOk(int $id, int $rows): void
    {
        $this->db()->createCommand()->update('library_use_imports', [
            'status' => 'ok', 'rows_written' => $rows, 'finished_at' => $this->timestamp(),
        ], ['id' => $id])->execute();
    }

    public function finishFailed(int $id, $message): void
    {
        $message = ApiKeyRedactor::redact($message);
        $value = '(?:<[^>\r\n]*>|"[^"\r\n]*"|\'[^\'\r\n]*\'|[A-Za-z0-9._~+\/=\-]+)';
        $redactedValue = '\\[REDACTED\\](?:' . $value . ')?';
        $message = preg_replace('/\bBearer\s+(?:' . $redactedValue . '|' . $value . ')/i', '[REDACTED]', $message);
        $message = preg_replace('/\bAuthorization\s*:\s*[^\r\n]*/i', '[REDACTED]', $message);
        $this->db()->createCommand()->update('library_use_imports', [
            'status' => 'failed', 'error_message' => $this->truncateCharacters($message),
            'finished_at' => $this->timestamp(),
        ], ['id' => $id])->execute();
    }

    private function db()
    {
        return $this->db ?: Yii::$app->db;
    }

    private function timestamp(): string
    {
        return (new \DateTime('now', new \DateTimeZone('America/New_York')))->format('Y-m-d H:i:s');
    }

    private function truncateCharacters(string $message): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($message, 0, 1000, 'UTF-8');
        }
        if (preg_match('/\A.{0,1000}/us', $message, $matches) === 1) {
            return $matches[0];
        }
        return ApiKeyRedactor::REDACTED;
    }
}

<?php

namespace app\commands;

use app\services\HistoryGroupKeyService;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\db\Query;

class HistoryGroupController extends Controller
{
    private const BATCH_SIZE = 500;

    public function actionBackfillQuestions()
    {
        $db = Yii::$app->db;
        $schema = $db->getTableSchema('query_jobs', true);
        if ($schema === null || $schema->getColumn('history_group_key') === null) {
            $this->stdout("query_jobs.history_group_key is unavailable; no rows backfilled.\n");
            return ExitCode::OK;
        }

        $lastId = null;
        $updated = 0;
        $skipped = 0;

        while (true) {
            $query = (new Query())
                ->select(['id', 'name', 'metadata', 'data_source'])
                ->from('query_jobs')
                ->where(['source' => 'nl', 'history_group_key' => null])
                ->orderBy(['id' => SORT_ASC])
                ->limit(self::BATCH_SIZE);
            if ($lastId !== null) {
                $query->andWhere(['>', 'id', $lastId]);
            }

            $rows = $query->all($db);
            if ($rows === []) {
                break;
            }
            $lastId = $rows[count($rows) - 1]['id'];

            $transaction = $db->beginTransaction();
            try {
                foreach ($rows as $row) {
                    $metadata = HistoryGroupKeyService::metadataArray($row['metadata'] ?? null);
                    $question = HistoryGroupKeyService::questionFromMetadata($metadata);
                    $context = $metadata['resolvedContext'] ?? [];
                    if (is_object($context)) {
                        $context = get_object_vars($context);
                    }
                    $campusValue = is_array($context) ? ($context['campus'] ?? null) : null;
                    $campus = is_scalar($campusValue) ? (string) $campusValue : null;
                    $key = $question === ''
                        ? null
                        : HistoryGroupKeyService::buildForQuestion($question, $row['data_source'] ?? null, $campus);

                    if ($key === null) {
                        $skipped++;
                        continue;
                    }

                    $updated += $db->createCommand(
                        'UPDATE query_jobs SET history_group_key = :key WHERE id = :id AND history_group_key IS NULL',
                        [':key' => $key, ':id' => $row['id']]
                    )->execute();
                }
                $transaction->commit();
            } catch (\Throwable $error) {
                $transaction->rollBack();
                throw $error;
            }
        }

        $this->stdout("Backfilled {$updated} Ask AI history rows ({$skipped} skipped).\n");
        return ExitCode::OK;
    }
}

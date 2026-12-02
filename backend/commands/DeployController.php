<?php

namespace app\commands;

use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

class DeployController extends Controller
{
    /**
     * Report active and stale running query jobs without changing them.
     */
    public function actionActiveJobs()
    {
        $cutoff = date('Y-m-d H:i:s', time() - 7200);

        try {
            $db = Yii::$app->db;
            $ids = $db->createCommand(
                'SELECT id FROM query_jobs WHERE status IN (:running, :cancelling) AND started_at >= :cutoff ORDER BY started_at ASC, id ASC',
                [':running' => 'running', ':cancelling' => 'cancelling', ':cutoff' => $cutoff]
            )->queryColumn();
            $staleCount = (int) $db->createCommand(
                'SELECT COUNT(*) FROM query_jobs WHERE status = :running AND started_at < :cutoff',
                [':running' => 'running', ':cutoff' => $cutoff]
            )->queryScalar();
        } catch (\Throwable $exception) {
            $this->stderr("Could not check active jobs.\n");
            return 2;
        }

        $this->stdout('Active jobs: ' . count($ids) . "\n");
        if ($ids) {
            $this->stdout('Active job IDs: ' . implode(', ', $ids) . "\n");
        }
        if ($staleCount > 0) {
            $this->stdout("Stale running jobs (older than 2 hours, not counted): {$staleCount}\n");
        }

        return $ids ? 1 : ExitCode::OK;
    }
}

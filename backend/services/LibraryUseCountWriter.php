<?php

namespace app\services;

use Yii;

class LibraryUseCountWriter
{
    private $db;

    public function __construct($db = null)
    {
        $this->db = $db;
    }

    public function writePeriod(
        string $source,
        string $placeKey,
        string $metric,
        string $grain,
        string $rangeStart,
        string $rangeEnd,
        array $rows,
        int $importId
    ): int {
        if (!in_array($grain, ['hour', 'day'], true)) {
            throw new \InvalidArgumentException('grain must be hour or day');
        }
        $start = $this->date($rangeStart);
        $end = $this->date($rangeEnd);
        if ($end < $start) {
            throw new \InvalidArgumentException('rangeEnd must be on or after rangeStart');
        }
        $rangeFrom = $start . ' 00:00:00';
        $rangeEndExclusive = new \DateTime($end . ' 00:00:00', new \DateTimeZone('America/New_York'));
        $rangeEndExclusive->modify('+1 day');
        $rangeTo = $rangeEndExclusive->format('Y-m-d H:i:s');
        $prepared = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['period_start']) || !array_key_exists('value', $row)) {
                throw new \InvalidArgumentException('Each row needs period_start and value');
            }
            $periodStart = $this->periodStart($row['period_start']);
            if ($periodStart < $rangeFrom || $periodStart >= $rangeTo) {
                throw new \InvalidArgumentException('A row falls outside the requested date range');
            }
            if (($grain === 'day' && substr($periodStart, 11) !== '00:00:00')
                || ($grain === 'hour' && (substr($periodStart, 14) !== '00:00' || substr($periodStart, 17) !== '00'))) {
                throw new \InvalidArgumentException('A row does not match its requested grain');
            }
            if (isset($seen[$periodStart])) {
                throw new \InvalidArgumentException('Duplicate period_start values are not allowed');
            }
            $seen[$periodStart] = true;
            if (!is_numeric($row['value'])) {
                throw new \InvalidArgumentException('A row value must be a finite decimal number');
            }
            $value = (float)$row['value'];
            if (!is_finite($value) || abs($value) >= 10000000000) {
                throw new \InvalidArgumentException('A row value does not fit DECIMAL(14,4)');
            }
            $value = round($value, 4, PHP_ROUND_HALF_UP);
            if (abs($value) >= 10000000000) {
                throw new \InvalidArgumentException('A rounded row value does not fit DECIMAL(14,4)');
            }
            $prepared[] = [$periodStart, number_format($value, 4, '.', '')];
        }

        $db = $this->db ?: Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            $db->createCommand(
                'DELETE FROM library_use_counts WHERE source = :source AND metric = :metric'
                    . ' AND place_key = :place_key AND grain = :grain AND period_start >= :range_from AND period_start < :range_to',
                [
                    ':source' => $source, ':metric' => $metric, ':place_key' => $placeKey, ':grain' => $grain,
                    ':range_from' => $rangeFrom, ':range_to' => $rangeTo,
                ]
            )->execute();
            foreach ($prepared as $row) {
                $db->createCommand()->insert('library_use_counts', [
                    'source' => $source, 'metric' => $metric, 'place_key' => $placeKey, 'grain' => $grain,
                    'period_start' => $row[0], 'value' => $row[1], 'import_id' => $importId,
                ])->execute();
            }
            $transaction->commit();
        } catch (\Throwable $error) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $error;
        }
        return count($prepared);
    }

    private function date(string $value): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $matches) !== 1
            || !checkdate((int)$matches[2], (int)$matches[3], (int)$matches[1])) {
            throw new \InvalidArgumentException('Dates must use Y-m-d');
        }
        return $value;
    }

    private function periodStart($value): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('period_start must use Y-m-d H:i:s');
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})\z/', $value, $matches) !== 1
            || !checkdate((int)$matches[2], (int)$matches[3], (int)$matches[1])
            || (int)$matches[4] > 23 || (int)$matches[5] > 59 || (int)$matches[6] > 59) {
            throw new \InvalidArgumentException('period_start must use Y-m-d H:i:s');
        }
        return $value;
    }
}

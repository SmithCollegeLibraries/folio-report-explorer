<?php

namespace app\services;

use app\exceptions\PolicyViolationException;

/**
 * Applies the shared policy checks to SQL executed against FOLIO.
 */
final class LdpSqlPolicyService
{
    const POLICY_MESSAGE = 'This query is blocked by reporting data policy.';

    public static function validate($sql)
    {
        try {
            SqlBuilderService::validateSafety((string) $sql);
            SqlBuilderService::validateTablePolicy((string) $sql);
        } catch (\InvalidArgumentException $exception) {
            throw new PolicyViolationException(self::POLICY_MESSAGE);
        }
    }

    public static function validateExportSql($sourceSql, $exportSql)
    {
        self::validate($sourceSql);
        self::validate($exportSql);
    }
}

<?php

namespace app\services;

final class HistoryGroupKeyService
{
    public static function metadataArray($metadata): array
    {
        if (is_string($metadata)) {
            $json = $metadata;
            $metadata = json_decode($json, true);
            if (is_string($metadata)) {
                $json = $metadata;
                $metadata = json_decode($json, true);
            }
            $root = ltrim($json);
            if (!is_array($metadata) || $root === '' || $root[0] !== '{') {
                return [];
            }
            return $metadata;
        }
        if (is_object($metadata)) {
            return get_object_vars($metadata);
        }
        return is_array($metadata) ? $metadata : [];
    }

    public static function questionFromMetadata($metadata): string
    {
        $metadata = self::metadataArray($metadata);
        foreach (['originalPrompt', 'originalName', 'nlPrompt'] as $key) {
            $value = $metadata[$key] ?? null;
            if (is_string($value) && preg_match('/\S/u', $value) === 1) {
                return trim($value);
            }
        }
        return '';
    }

    public static function buildForStoredRow($metadata, ?string $dataSource): ?string
    {
        $metadata = self::metadataArray($metadata);
        $context = $metadata['resolvedContext'] ?? [];
        if (is_object($context)) {
            $context = get_object_vars($context);
        }
        $campus = is_array($context) ? ($context['campus'] ?? null) : null;
        if (!is_string($campus) || preg_match('/\S/u', $campus) !== 1) {
            $campus = null;
        }

        return self::buildForQuestion(self::questionFromMetadata($metadata), $dataSource, $campus);
    }

    /**
     * Normalize a question without merging distinct query terms or comparison operators.
     */
    public static function normalizeQuestion(string $question): string
    {
        if (!mb_check_encoding($question, 'UTF-8')) {
            return '';
        }
        if (class_exists('Normalizer')) {
            $normalized = \Normalizer::normalize($question, \Normalizer::FORM_C);
            if ($normalized !== false) {
                $question = $normalized;
            }
        }

        $question = mb_strtolower($question, 'UTF-8');
        $question = str_replace(["'", '’'], '', $question);
        $question = preg_replace('/[?!;"“”()\[\]{}¿¡]/u', ' ', $question);
        $question = preg_replace('/(?<!\p{Nd})[.,:]|[.,:](?!\p{Nd})/u', ' ', $question);
        $tokens = preg_split('/\s+/u', $question, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($tokens)) {
            return '';
        }

        $leadingFillers = ['please', 'show', 'tell', 'give', 'me', 'the', 'a', 'an'];
        $leadingPairs = ['can you', 'could you', 'would you'];
        while ($tokens !== []) {
            if (in_array($tokens[0], $leadingFillers, true)) {
                array_shift($tokens);
                continue;
            }
            if (count($tokens) > 1 && in_array($tokens[0] . ' ' . $tokens[1], $leadingPairs, true)) {
                array_splice($tokens, 0, 2);
                continue;
            }
            break;
        }

        $tokens = array_values(array_filter($tokens, function ($token) {
            return $token !== 'please';
        }));
        return implode(' ', $tokens);
    }

    /**
     * Build a key for new Ask AI runs. Grouping ignores conversation and follow-up context, although
     * follow-up context is stored for some runs. Saved refreshes use an empty campus; expanded groups
     * show no SQL or error inline for failed or cancelled members.
     */
    public static function buildForQuestion(string $question, ?string $dataSource, ?string $campus): ?string
    {
        $normalized = self::normalizeQuestion($question);
        if ($normalized === '') {
            return null;
        }
        $dataSource = strtolower(trim((string) $dataSource));
        $campus = mb_strtolower(trim((string) $campus), 'UTF-8');
        $encoded = json_encode([
            'kind' => 'nl',
            'question' => $normalized,
            'dataSource' => $dataSource === '' ? 'folio' : $dataSource,
            'campus' => $campus,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $encoded === false ? null : sha1($encoded);
    }

    public static function build($reportTemplateId, array $boundParams, $exportKind, $outputMode): string
    {
        ksort($boundParams, SORT_STRING);
        $encoded = json_encode([
            'reportTemplateId' => $reportTemplateId,
            'boundParams' => $boundParams,
            'exportKind' => $exportKind,
            'outputMode' => $outputMode,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            throw new \InvalidArgumentException('Report parameters could not be encoded for history grouping.');
        }
        return sha1($encoded);
    }

    public static function groupId($ownerId, $historyGroupKey): ?string
    {
        if ($ownerId === null || $historyGroupKey === null) {
            return null;
        }
        return sha1((string) $ownerId . ':' . (string) $historyGroupKey);
    }
}

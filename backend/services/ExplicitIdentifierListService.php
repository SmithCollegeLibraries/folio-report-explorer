<?php

namespace app\services;

/**
 * Reads an instance HRID list that follows a detached-list prompt label.
 */
final class ExplicitIdentifierListService
{
    public const HRID_TOKEN = 'in[0-9][a-z0-9_-]*';
    public const OUTPUT_ACTIONS = 'show|include|return|display|provide|generate|create';

    public const INSTANCE_LABEL = 'instance\s*(?:numbers?|hrids?)';
    private const DETACHED_MARKER = '(?:\b(?:below|following|these|as\s+follows)\b|:)';

    public static function extractDetachedValues(string $prompt): array
    {
        if (!self::hasDetachedListLabel($prompt)) {
            return [];
        }

        $token = self::HRID_TOKEN;
        $pattern = '/(?<![a-z0-9_-])(' . $token . '(?:[\s,;]+' . $token . ')*)[\s\p{P}]*\z/iu';
        if (preg_match($pattern, $prompt, $block, PREG_OFFSET_CAPTURE) !== 1) {
            return [];
        }

        preg_match_all('/' . $token . '/i', $block[1][0], $matches, PREG_OFFSET_CAPTURE);
        $values = [];
        foreach ($matches[0] as $match) {
            $values[] = [
                'value' => $match[0],
                'offset' => $block[1][1] + $match[1],
                'anchorOffset' => null,
                'conjunction' => false,
            ];
        }
        return $values;
    }

    public static function mergeHridValues(
        string $prompt,
        array $anchoredValues,
        array $detachedValues,
        array $barcodeValues
    ): array {
        $barcodeOffsets = [];
        foreach ($barcodeValues as $value) {
            $barcodeOffsets[(int)$value['offset']] = true;
        }
        $detachedOffsets = [];
        foreach ($detachedValues as $value) {
            $detachedOffsets[(int)$value['offset']] = true;
        }

        $values = array_merge($anchoredValues, $detachedValues);
        usort($values, function (array $left, array $right): int {
            return $left['offset'] - $right['offset'];
        });

        $hrids = [];
        foreach ($values as $value) {
            $offset = (int)$value['offset'];
            if (isset($barcodeOffsets[$offset])) {
                continue;
            }
            if (!isset($detachedOffsets[$offset])
                && !empty($value['conjunction'])
                && self::hasOutputActionBefore($prompt, (int)$value['anchorOffset'])
                && !self::hasEarlierIdentifier($value, $anchoredValues)) {
                continue;
            }
            $hrids[] = (string)$value['value'];
        }
        return $hrids;
    }

    private static function hasDetachedListLabel(string $prompt): bool
    {
        return preg_match(
            '/(?:\b' . self::INSTANCE_LABEL . '\b[^.!?]*' . self::DETACHED_MARKER
                . '|' . self::DETACHED_MARKER . '[^.!?]*\b' . self::INSTANCE_LABEL . '\b)/i',
            $prompt
        ) === 1;
    }

    private static function hasOutputActionBefore(string $prompt, int $offset): bool
    {
        return preg_match(
            '/\b(?:' . self::OUTPUT_ACTIONS . ')\b[^.!?]*\z/i',
            substr($prompt, 0, $offset)
        ) === 1;
    }

    private static function hasEarlierIdentifier(array $value, array $identifiers): bool
    {
        $anchorOffset = (int)$value['anchorOffset'];
        foreach ($identifiers as $identifier) {
            if ((int)$identifier['offset'] < $anchorOffset) {
                return true;
            }
        }
        return false;
    }
}

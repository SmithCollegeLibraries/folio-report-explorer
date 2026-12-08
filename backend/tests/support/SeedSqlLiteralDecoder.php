<?php

function seedReportPolicyDecode(string $value): string
{
    $value = str_replace("''", "'", $value);
    $decoded = '';
    $length = strlen($value);
    for ($index = 0; $index < $length; $index++) {
        if ($value[$index] !== '\\' || $index + 1 >= $length) {
            $decoded .= $value[$index];
            continue;
        }

        $index++;
        switch ($value[$index]) {
            case '0': $decoded .= "\0"; break;
            case 'b': $decoded .= "\x08"; break;
            case 'n': $decoded .= "\n"; break;
            case 'r': $decoded .= "\r"; break;
            case 't': $decoded .= "\t"; break;
            case 'Z': $decoded .= "\x1a"; break;
            default: $decoded .= $value[$index]; break;
        }
    }
    return $decoded;
}

function seedReportPolicyScanQuotedValue(string $statement, int &$offset): string
{
    if (!isset($statement[$offset]) || $statement[$offset] !== "'") {
        throw new RuntimeException('Expected a quoted SQL string value.');
    }
    $offset++;
    $value = '';
    $length = strlen($statement);
    while ($offset < $length) {
        $character = $statement[$offset];
        if ($character === '\\' && $offset + 1 < $length) {
            $value .= $character . $statement[$offset + 1];
            $offset += 2;
            continue;
        }
        if ($character === "'") {
            if ($offset + 1 < $length && $statement[$offset + 1] === "'") {
                $value .= "''";
                $offset += 2;
                continue;
            }
            $offset++;
            return $value;
        }
        $value .= $character;
        $offset++;
    }
    throw new RuntimeException('Unterminated SQL string value.');
}

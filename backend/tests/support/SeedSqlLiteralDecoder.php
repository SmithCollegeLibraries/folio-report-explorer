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

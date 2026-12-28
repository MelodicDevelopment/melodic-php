<?php

declare(strict_types=1);

namespace Melodic\Data;

/**
 * Strict string → int conversion for wire input, shared by model binding and
 * route-parameter coercion.
 *
 * @internal
 */
final class IntegerParser
{
    /** The integer, or null when $value is not one or does not fit in an int. */
    public static function parse(string $value): ?int
    {
        if (preg_match('/^-?\d+$/D', $value) !== 1) {
            return null;
        }

        // An (int) cast silently clamps digits that overflow PHP_INT_MAX;
        // FILTER_VALIDATE_INT rejects them (it also rejects leading zeros,
        // so those are stripped first).
        $negative = $value[0] === '-';
        $digits = ltrim($negative ? substr($value, 1) : $value, '0');

        if ($digits === '') {
            return 0;
        }

        $number = filter_var(($negative ? '-' : '') . $digits, FILTER_VALIDATE_INT);

        return $number === false ? null : $number;
    }
}

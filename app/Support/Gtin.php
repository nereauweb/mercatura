<?php

declare(strict_types=1);

namespace App\Support;

/** GTIN-8, -12 (UPC), -13 (EAN) and -14: length and check digit (GS1 modulo 10). */
final class Gtin
{
    /** The code as published, or null when it is not a valid GTIN. Only surrounding spaces are forgiven. */
    public static function clean(?string $code): ?string
    {
        $code = trim((string) $code);

        return self::isValid($code) ? $code : null;
    }

    public static function isValid(string $code): bool
    {
        // All zeros has a right check digit and means nothing.
        if (preg_match('/^(?:\d{8}|\d{12,14})$/D', $code) !== 1 || trim($code, '0') === '') {
            return false;
        }
        $digits = str_split(str_pad($code, 14, '0', STR_PAD_LEFT));
        $sum = 0;
        foreach (array_slice($digits, 0, 13) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === (int) $digits[13];
    }
}

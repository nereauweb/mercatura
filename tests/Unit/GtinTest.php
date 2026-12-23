<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Gtin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GtinTest extends TestCase
{
    /** @return array<string, array{0: string|null, 1: string|null}> */
    public static function codes(): array
    {
        return [
            'EAN-13' => ['4006381333931', '4006381333931'],
            'padded by the supplier' => ['4006381333931   ', '4006381333931'],
            'UPC-12' => ['036000291452', '036000291452'],
            'EAN-8' => ['73513537', '73513537'],
            'GTIN-14' => ['10614141000415', '10614141000415'],
            'wrong check digit' => ['4006381333932', null],
            'twelve digits of an EAN-13 without the last' => ['400638133393', null],
            'eleven digits' => ['03600029145', null],
            'with a suffix' => ['4006381333931.3', null],
            'letters' => ['40063813339AB', null],
            'zeros' => ['0000000000000', null],
            'empty' => ['', null],
            'spaces' => ['   ', null],
            'missing' => [null, null],
        ];
    }

    #[DataProvider('codes')]
    public function test_only_codes_with_a_right_check_digit_are_kept(?string $code, ?string $expected): void
    {
        $this->assertSame($expected, Gtin::clean($code));
    }
}

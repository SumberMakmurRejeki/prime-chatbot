<?php

namespace Tests\Unit;

use App\Services\PM\PmWarningService;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PmMeasuredValueNormalizationTest extends TestCase
{
    #[DataProvider('validValues')]
    public function test_valid_decimal_values_are_normalized_without_rounding(mixed $input, ?string $expected): void
    {
        $this->assertSame($expected, app(PmWarningService::class)->normalizeMeasuredValue($input, 'value'));
    }

    public static function validValues(): array
    {
        return [
            'integer' => [5, '5.00'],
            'decimal' => ['2.5', '2.50'],
            'comma decimal' => ['5,50', '5.50'],
            'comma scale padding' => ['5,5', '5.50'],
            'dot decimal' => ['5.50', '5.50'],
            'small comma decimal' => ['0,01', '0.01'],
            'negative comma decimal' => ['-2,25', '-2.25'],
            'negative zero' => ['-0.00', '0.00'],
            'empty' => ['', null],
            'whitespace' => [" \t\n", null],
            'maximum decimal' => ['9999999999.99', '9999999999.99'],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_invalid_precision_and_notation_are_rejected(mixed $input): void
    {
        try {
            app(PmWarningService::class)->normalizeMeasuredValue($input, 'value');
            $this->fail('Nilai yang tidak kompatibel dengan DECIMAL(12,2) seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('value', $exception->errors());
        }
    }

    public static function invalidValues(): array
    {
        return [
            'extra dot precision' => ['5.555'],
            'extra comma precision' => ['5,555'],
            'scientific notation' => ['1e3'],
            'uppercase scientific notation' => ['1E-2'],
            'mixed separators indonesia' => ['1.234,56'],
            'mixed separators english' => ['1,234.56'],
            'over precision' => ['10000000000'],
            'over scale at maximum' => ['9999999999.999'],
            'non numeric infinity' => ['Infinity'],
            'non numeric nan' => ['NaN'],
            'positive infinity float' => [INF],
            'negative infinity float' => [-INF],
            'nan float' => [NAN],
            'bare comma' => [','],
            'bare dot' => ['.'],
            'array' => [[1]],
        ];
    }

    #[DataProvider('conditionSemantics')]
    public function test_condition_warning_uses_only_frozen_semantic(?string $semantic, bool $expectedWarning): void
    {
        $result = app(PmWarningService::class)->evaluateCondition($semantic);

        $this->assertSame(['is_warning', 'warning_message'], array_keys($result));
        $this->assertSame($expectedWarning, $result['is_warning']);
        $this->assertSame($expectedWarning, is_string($result['warning_message']) && $result['warning_message'] !== '');

        if ($expectedWarning) {
            $this->assertStringContainsString('NG', $result['warning_message']);
        } else {
            $this->assertNull($result['warning_message']);
        }
    }

    public static function conditionSemantics(): array
    {
        return [
            'ng' => ['ng', true],
            'case insensitive ng' => ['NG', true],
            'ok' => ['ok', false],
            'unanswered' => [null, false],
            'empty' => ['', false],
            'unknown semantic' => ['unknown', false],
            'label mentioning ng' => ['NG pada label', false],
        ];
    }
}

<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\MarginTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MarginTargetTest extends TestCase
{
    public function testNormalizesPercentAtBothBounds(): void
    {
        $target = new MarginTarget();

        self::assertSame('0.00', $target->normalize('0'));
        self::assertSame('9.50', $target->normalize('09.5'));
        self::assertSame('99.99', $target->normalize('99.99'));
    }

    #[DataProvider('invalidTargets')]
    public function testRejectsInvalidPercent(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new MarginTarget())->normalize($value);
    }

    public static function invalidTargets(): array
    {
        return [[''], ['-0.01'], ['100'], ['99.999'], ['1,25'], ['20%'], ['1e1'], ["20\n"]];
    }

    #[DataProvider('eligibleRows')]
    public function testAssessesAnEligibleRow(
        string $revenue,
        string $net,
        string $contribution,
        string $target,
        array $expected
    ): void {
        $row = [
            'revenue' => $revenue,
            'net' => $net,
            'contribution' => $contribution,
            'credit_lines' => 0
        ];

        self::assertSame(
            array_combine(
                ['target_status', 'target_revenue', 'discount_room', 'price_gap', 'break_even_revenue'],
                $expected
            ),
            (new MarginTarget())->assess($row, $target)
        );
    }

    public static function eligibleRows(): array
    {
        return [
            'typical room' => [
                '100.0000', '100.0000', '30.00000000', '20.00',
                ['met', '87.5000', '12.5000', '0.0000', '70.0000']
            ],
            'exact target' => [
                '100.0000', '100.0000', '20.00000000', '20.00',
                ['met', '100.0000', '0.0000', '0.0000', '80.0000']
            ],
            'just below a displayed 20 percent' => [
                '100.0000', '100.0000', '19.99999999', '20.00',
                ['below', '100.0001', '0.0000', '0.0001', '80.0001']
            ],
            'loss at zero target' => [
                '100.0000', '100.0000', '-0.00000001', '0.00',
                ['below', '100.0001', '0.0000', '0.0001', '100.0001']
            ],
            'fractional rounding narrows room' => [
                '100.0000', '100.0000', '29.99999999', '20.00',
                ['met', '87.5001', '12.4999', '0.0000', '70.0001']
            ],
            'merchandise net caps room' => [
                '100.0000', '5.0000', '30.00000000', '20.00',
                ['met', '87.5000', '5.0000', '0.0000', '70.0000']
            ],
            'rebates leave positive revenue' => [
                '5.0000', '8.0000', '6.00000000', '99.99',
                ['met', '0.0000', '4.9999', '0.0000', '0.0000']
            ],
            'maximum target with tiny positive cost' => [
                '1.0000', '1.0000', '0.99999999', '99.99',
                ['met', '0.0001', '0.9999', '0.0000', '0.0001']
            ]
        ];
    }

    #[DataProvider('unavailableRows')]
    public function testOmitsAmountsWhenAssessmentIsUnavailable(array $overrides, string $expected): void
    {
        $row = $overrides + [
            'revenue' => '100.0000',
            'net' => '100.0000',
            'contribution' => '30.00000000',
            'credit_lines' => 0
        ];

        self::assertSame([
            'target_status' => $expected,
            'target_revenue' => null,
            'discount_room' => null,
            'price_gap' => null,
            'break_even_revenue' => null
        ], (new MarginTarget())->assess($row, '20.00'));
    }

    public static function unavailableRows(): array
    {
        return [
            'incomplete takes precedence' => [['contribution' => null, 'credit_lines' => 1], 'incomplete'],
            'missing line cost' => [['missing' => 1], 'incomplete'],
            'missing settlement cost' => [['missing_costs' => 'shipping'], 'incomplete'],
            'credit memo' => [['credit_lines' => 1], 'ineligible'],
            'zero revenue' => [['revenue' => '0.0000'], 'ineligible'],
            'negative revenue' => [['revenue' => '-1.0000'], 'ineligible'],
            'zero net' => [['net' => '0.0000'], 'ineligible'],
            'negative net' => [['net' => '-1.0000'], 'ineligible']
        ];
    }
}

<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\ComparisonPeriod;
use KramKit\ProfitMarginReports\Model\ContributionBridge;
use KramKit\ProfitMarginReports\Model\MarginTarget;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Calculator;
use KramKit\ProfitMarginReports\Model\DocumentReader;
use KramKit\ProfitMarginReports\Model\Period;
use KramKit\ProfitMarginReports\Model\Report;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class ReportTest extends TestCase
{
    public function testStoreTimezoneAndOrderAreUsedForTheRead(): void
    {
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([3 => new \stdClass()]);
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::once())->method('getValue')
            ->with('general/locale/timezone', ScopeInterface::SCOPE_STORE, 3)->willReturn('Europe/Berlin');
        $reader = $this->createMock(DocumentReader::class);
        $reader->expects(self::once())->method('lines')->with(3, self::callback(
            static fn (Period $period): bool => $period->startUtc === '2026-03-28 23:00:00'
                && $period->endUtc === '2026-03-29 22:00:00'
        ), '10001', false, 'Café')->willReturn((static function (): \Generator { yield from []; })());
        $result = (new Report(
            $stores,
            $config,
            $reader,
            new Calculator(),
            $this->createStub(Journal::class),
            new MarginTarget(),
            new ComparisonPeriod(),
            new ContributionBridge()
        ))->run(
            3, '2026-03-29', '2026-03-29', 'day', 'retain', 'Café', '10001'
        );
        self::assertSame(3, $result['store_id']);
        self::assertSame('Europe/Berlin', $result['timezone']);
        self::assertSame('day', $result['group']);
        self::assertSame('retain', $result['returns']);
        self::assertSame('Café', $result['sku']);
        self::assertSame('10001', $result['order']);
        self::assertSame([], $result['currencies']);
    }

    public function testUnknownStoreIsRejectedBeforeReading(): void
    {
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([3 => new \stdClass()]);
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::never())->method('getValue');
        $reader = $this->createMock(DocumentReader::class);
        $reader->expects(self::never())->method('lines');
        $this->expectException(InvalidArgumentException::class);
        (new Report(
            $stores,
            $config,
            $reader,
            new Calculator(),
            $this->createStub(Journal::class),
            new MarginTarget(),
            new ComparisonPeriod(),
            new ContributionBridge()
        ))->run(4, '2026-01-01', '2026-01-02');
    }

    public function testInvalidGroupingIsRejectedBeforeReading(): void
    {
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([3 => new \stdClass()]);
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn('UTC');
        $reader = $this->createMock(DocumentReader::class);
        $reader->expects(self::never())->method('lines');
        $this->expectException(InvalidArgumentException::class);
        (new Report(
            $stores,
            $config,
            $reader,
            new Calculator(),
            $this->createStub(Journal::class),
            new MarginTarget(),
            new ComparisonPeriod(),
            new ContributionBridge()
        ))->run(3, '2026-01-01', '2026-01-02', 'bad');
    }

    public function testControlCharactersInFiltersAreRejectedBeforeReading(): void
    {
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([3 => new \stdClass()]);
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn('UTC');
        $reader = $this->createMock(DocumentReader::class);
        $reader->expects(self::never())->method('lines');
        $this->expectException(InvalidArgumentException::class);
        (new Report(
            $stores,
            $config,
            $reader,
            new Calculator(),
            $this->createStub(Journal::class),
            new MarginTarget(),
            new ComparisonPeriod(),
            new ContributionBridge()
        ))->run(3, '2026-01-01', '2026-01-02', 'sku', 'reverse', "A\nB");
    }
}

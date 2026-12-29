<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Sync;

use KramKit\ProfitMarginReports\Model\Sync\Feed;
use KramKit\ProfitMarginReports\Model\Sync\ProviderInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FeedTest extends TestCase
{
    private const DAY = '2026-12-28';

    /**
     * Preserve observed micros and round signed values once at the ledger boundary.
     */
    public function testRoundsSignedAmounts(): void
    {
        $amounts = ['1.234549', '1.234550', '-1.234549', '-1.234550', '-0.000001', '0'];
        $events = [];
        foreach ($amounts as $index => $amount) {
            $events[] = array_replace($this->entry(), ['id' => 'id' . $index, 'amount' => $amount]);
        }
        $provider = $this->createMock(ProviderInterface::class);
        $provider->expects(self::once())->method('fetch')->with(['token' => 'secret'], self::DAY)->willReturn($events);
        $result = (new Feed(['google' => $provider]))->read('google', ['token' => 'secret'], self::DAY);
        $observed = $amounts;
        $observed[5] = '0.000000';
        self::assertSame($observed, array_values(array_column($result, 'observed')));
        self::assertSame(
            ['1.2345', '1.2346', '-1.2345', '-1.2346', '0.0000', '0.0000'],
            array_values(array_column($result, 'amount'))
        );
        self::assertSame('id0', $result['id0']['id']);
    }

    /**
     * Reject inconsistent evidence without exposing provider data.
     *
     * @param array $changes
     */
    #[DataProvider('invalidEntries')]
    public function testRejectsInvalidEvidence(array $changes): void
    {
        $provider = $this->createMock(ProviderInterface::class);
        $provider->expects(self::once())->method('fetch')->willReturn([array_replace($this->entry(), $changes)]);
        try {
            (new Feed(['google' => $provider]))->read('google', [], self::DAY);
            self::fail('Expected invalid evidence.');
        } catch (LocalizedException $exception) {
            self::assertStringNotContainsString('secret', $exception->getMessage());
        }
    }

    /**
     * @return array
     */
    public static function invalidEntries(): array
    {
        return [
            [['id' => '../secret']],
            [['id' => str_repeat('x', 181)]],
            [['amount' => '1e5']],
            [['amount' => '1.1234567']],
            [['amount' => '1234567890123']],
            [['amount' => '999999999999.999999']],
            [['amount' => '-999999999999.999999']],
            [['currency' => 'eur']],
            [['date' => '2026-12-29']],
            [['category' => 'payment']],
            [['type' => 'unknown']],
        ];
    }

    /**
     * Duplicate IDs cannot overwrite earlier evidence.
     */
    public function testRejectsDuplicates(): void
    {
        $provider = $this->createMock(ProviderInterface::class);
        $provider->expects(self::once())->method('fetch')->willReturn([$this->entry(), $this->entry()]);
        $this->expectException(LocalizedException::class);
        (new Feed(['google' => $provider]))->read('google', [], self::DAY);
    }

    /**
     * Reject the entire snapshot when the event limit is exceeded.
     */
    public function testRejectsOversizedSnapshot(): void
    {
        $events = [];
        for ($i = 0; $i < 501; $i++) {
            $events[] = array_replace($this->entry(), ['id' => (string)$i]);
        }
        $provider = $this->createMock(ProviderInterface::class);
        $provider->expects(self::once())->method('fetch')->willReturn($events);
        $this->expectException(LocalizedException::class);
        (new Feed(['google' => $provider]))->read('google', [], self::DAY);
    }

    /**
     * Reject unknown provider names without accessing an unregistered adapter.
     */
    public function testRejectsUnknownProvider(): void
    {
        $this->expectException(LocalizedException::class);
        (new Feed([]))->read('unknown', [], self::DAY);
    }

    /**
     * Payment providers accept only payment evidence.
     */
    public function testChecksProviderCategory(): void
    {
        $provider = $this->createMock(ProviderInterface::class);
        $provider->expects(self::once())->method('fetch')->willReturn([
            array_replace($this->entry(), ['category' => 'payment']),
        ]);
        $result = (new Feed(['stripe' => $provider]))->read('stripe', [], self::DAY);
        self::assertSame('payment', $result['campaign:2026-12-28']['category']);
    }

    /**
     * @return array
     */
    private function entry(): array
    {
        return [
            'id' => 'campaign:2026-12-28', 'date' => self::DAY, 'amount' => '1',
            'currency' => 'EUR', 'category' => 'advertising', 'type' => 'invoice',
        ];
    }
}

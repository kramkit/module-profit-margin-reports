<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Sync;

use KramKit\ProfitMarginReports\Cron\Sync;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Sync\Runner;
use KramKit\ProfitMarginReports\Model\Sync\Settings;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SettingsTest extends TestCase
{
    private const PROFILE = ['enabled' => true, 'account_id' => 'account-1', 'api_key' => 'secret'];

    #[DataProvider('invalidProfiles')]
    public function testInvalidConnectionStopsBeforeFetch(array $values): void
    {
        $settings = $this->settings($values);
        $this->expectException(LocalizedException::class);
        $settings->get(1, 'easypost');
    }

    public static function invalidProfiles(): array
    {
        return [
            [[]],
            [[1 => ['easypost' => ['enabled' => 'true'] + self::PROFILE]]],
            [[1 => ['easypost' => ['api_key' => "abc\nsecret"] + self::PROFILE]]],
            [[1 => ['easypost' => ['lookback' => 0] + self::PROFILE]]],
            [[1 => ['easypost' => ['lag_days' => 31] + self::PROFILE]]],
            [[1 => ['easypost' => ['allocation' => 'random'] + self::PROFILE]]],
            [[1 => ['easypost' => self::PROFILE], 2 => ['easypost' => ['api_key' => 'different'] + self::PROFILE]]],
            [[1 => ['easypost' => self::PROFILE], 2 => ['easypost' => ['account_id' => 'other'] + self::PROFILE]]]
        ];
    }

    public function testTimezoneMismatchStopsAdImports(): void
    {
        $settings = $this->settings([1 => ['meta_ads' => [
            'account_timezone' => 'UTC', 'access_token' => 'token', 'account_id' => '123', 'enabled' => true
        ]]]);
        $this->expectException(LocalizedException::class);
        $settings->get(1, 'meta_ads');
    }

    public function testAutomaticSyncRequiresAdditionalOptIn(): void
    {
        $settings = $this->settings([1 => [
            'easypost' => self::PROFILE,
            'stripe' => ['enabled' => false, 'automatic' => true] + self::PROFILE
        ]]);
        self::assertSame([['store_id' => 1, 'provider' => 'easypost', 'automatic' => false]], $settings->enabled());
        self::assertSame('hold', $settings->get(1, 'easypost')['ad_rule']);
        $journal = $this->createMock(Journal::class);
        $journal->expects(self::never())->method('due');
        $runner = $this->createMock(Runner::class);
        $runner->expects(self::never())->method('run');
        (new Sync($settings, $journal, $runner, $this->createStub(LoggerInterface::class)))->execute();
    }

    public function testFailureDoesNotBlockOtherProvidersOrExposePayload(): void
    {
        $settings = $this->settings([1 => [
            'easypost' => ['automatic' => true] + self::PROFILE, 'shippo' => ['automatic' => true] + self::PROFILE
        ]]);
        $journal = $this->createStub(Journal::class);
        $journal->method('due')->willReturn(['2026-05-01']);
        $runner = $this->createMock(Runner::class);
        $runner->expects(self::exactly(2))->method('run')->willReturnCallback(
            static function ($store, $provider, $day, $apply): array {
                self::assertTrue($apply);
                if ($provider === 'easypost') {
                    throw new \RuntimeException('sensitive-payload');
                }
                self::assertSame('shippo', $provider);
                return ['held_count' => 0];
            }
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::stringContains('failed'),
            ['store' => 1, 'provider' => 'easypost']
        );
        (new Sync($settings, $journal, $runner, $logger))->execute();
    }

    private function settings(array $connections): Settings
    {
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('getConfigData')->willReturn($connections);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([1 => new \stdClass(), 2 => new \stdClass()]);
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturn('Europe/Amsterdam');
        return new Settings($deployment, $stores, $scope);
    }
}

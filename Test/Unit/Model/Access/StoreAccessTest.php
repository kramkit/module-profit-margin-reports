<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model\Access;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Access\StoreAccess;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StoreAccessTest extends TestCase
{
    public function testAbsentMappingRetainsAllStoreViewsAndExcludesAdminStore(): void
    {
        $access = $this->access([]);
        self::assertSame([1, 2], array_keys($access->stores()));
        self::assertSame(1, $access->select(null));
        self::assertSame(2, $access->requireStore('2'));
    }

    public function testExplicitGrantsFilterTheSelectorAndDefaultStore(): void
    {
        $access = $this->access([StoreAccess::CONFIG_KEY => [42 => [2], 43 => [1]]]);
        self::assertSame([2], array_keys($access->stores()));
        self::assertSame(2, $access->select(null));
        self::assertSame(2, $access->requireStore(2));
        $this->expectException(AuthorizationException::class);
        $access->requireStore('1');
    }

    #[DataProvider('deniedMappings')]
    public function testConfiguredMissingOrMalformedGrantsDenyAccess(mixed $mapping): void
    {
        $access = $this->access([StoreAccess::CONFIG_KEY => $mapping]);
        self::assertSame([], $access->stores());
        $this->expectException(AuthorizationException::class);
        $access->select(null);
    }

    public static function deniedMappings(): array
    {
        return [
            'explicit null' => [null],
            'disabled is not unrestricted' => [false],
            'string' => ['all'],
            'empty map' => [[]],
            'missing administrator' => [[43 => [1]]],
            'empty grant' => [[42 => []]],
            'wildcard' => [[42 => '*']],
            'zero administrator' => [[0 => [1]]],
            'noncanonical administrator' => [['042' => [1]]],
            'named administrator' => [['owner' => [1]]],
            'invalid other administrator' => [[42 => [1], 43 => null]],
            'zero store' => [[42 => [0]]],
            'string store' => [[42 => ['1']]],
            'fractional store' => [[42 => [1.0]]],
            'boolean store' => [[42 => [true]]],
            'negative store' => [[42 => [-1]]],
            'removed store' => [[42 => [99]]],
            'duplicate store' => [[42 => [1, 1]]],
            'map in place of list' => [[42 => ['store' => 1]]],
            'malformed other grant' => [[42 => [1], 43 => [99]]]
        ];
    }

    #[DataProvider('invalidSelections')]
    public function testStoreSelectionRejectsCoercionAndExplicitInvalidInput(mixed $selection): void
    {
        $access = $this->access([]);
        $this->expectException(InvalidArgumentException::class);
        $access->select($selection);
    }

    public static function invalidSelections(): array
    {
        return [
            [''], ['0'], [0], [-1], ['01'], ['+1'], [' 1'], ['1 '], ['1.0'], [1.0],
            ['1e0'], ['1x'], [true], [false], [[]], [['1']], [new \stdClass()],
            [(string)PHP_INT_MAX . '0']
        ];
    }

    public function testUnknownStoreIsDeniedWithoutFallback(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->access([])->select('99');
    }

    public function testMissingAdministratorNeverReceivesStoreDataEvenWithoutMapping(): void
    {
        self::assertSame([], $this->access([], null)->stores());
    }

    public function testGrantRevocationIsRevalidatedOnTheSameService(): void
    {
        $configuration = $this->createStub(DeploymentConfig::class);
        $configuration->method('getConfigData')->willReturnOnConsecutiveCalls(
            [StoreAccess::CONFIG_KEY => [42 => [1]]],
            [StoreAccess::CONFIG_KEY => [42 => []]]
        );
        $access = $this->access([], 42, $configuration);
        self::assertSame(1, $access->requireStore('1'));
        $this->expectException(AuthorizationException::class);
        $access->requireStore('1');
    }

    /**
     * @param array $configuration
     * @param int|null $actor
     * @param DeploymentConfig|null $deployment
     */
    private function access(
        array $configuration,
        ?int $actor = 42,
        ?DeploymentConfig $deployment = null
    ): StoreAccess {
        if ($deployment === null) {
            $deployment = $this->createStub(DeploymentConfig::class);
            $deployment->method('getConfigData')->willReturn($configuration);
        }
        $user = $actor === null ? null : $this->createStub(User::class);
        $user?->method('getId')->willReturn($actor);
        $auth = $this->createStub(Session::class);
        $auth->method('__call')->willReturn($user);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([
            0 => $this->createStub(StoreInterface::class),
            1 => $this->createStub(StoreInterface::class),
            2 => $this->createStub(StoreInterface::class)
        ]);
        return new StoreAccess($deployment, $auth, $stores);
    }
}

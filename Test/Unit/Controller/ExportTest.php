<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Controller;

use KramKit\ProfitMarginReports\Model\Access\ExportLog;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Report\Export;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Report\Index;
use KramKit\ProfitMarginReports\Model\Csv;
use KramKit\ProfitMarginReports\Model\Report;
use Magento\Backend\App\Action\Context;
use Magento\Framework\AuthorizationInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class ExportTest extends TestCase
{
    #[DataProvider('grants')]
    public function testReportAccessAndExportAccessAreBothRequired(array $grants, bool $expected): void
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => in_array($resource, $grants, true)
        );
        $context = $this->createStub(Context::class);
        $context->method('getAuthorization')->willReturn($authorization);
        $controller = new class ($context, $this->createStub(Report::class), new Csv(), new NullLogger(), $this->createStub(ExportLog::class)) extends Export {
            public function permitted(): bool
            {
                return $this->_isAllowed();
            }
        };
        self::assertSame($expected, $controller->permitted());
    }

    public static function grants(): array
    {
        return [
            'no permissions' => [[], false],
            'view only' => [[Index::ADMIN_RESOURCE], false],
            'export only' => [[Export::ADMIN_RESOURCE], false],
            'paired permissions' => [[Index::ADMIN_RESOURCE, Export::ADMIN_RESOURCE], true]
        ];
    }
}

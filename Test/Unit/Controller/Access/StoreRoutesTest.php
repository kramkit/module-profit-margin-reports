<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Controller\Access;

use KramKit\ProfitMarginReports\Model\Access\ExportLog;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Book\Close;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Book\Export as BookExport;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Costs\Apply;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Costs\Preview;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Report\Export;
use KramKit\ProfitMarginReports\Model\Access\StoreAccess;
use KramKit\ProfitMarginReports\Model\Cost\Input;
use KramKit\ProfitMarginReports\Model\Cost\Ledger;
use KramKit\ProfitMarginReports\Model\Cost\PreviewState;
use KramKit\ProfitMarginReports\Model\Csv;
use KramKit\ProfitMarginReports\Model\Index\Book;
use KramKit\ProfitMarginReports\Model\Index\PeriodClose;
use KramKit\ProfitMarginReports\Model\Report;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Request\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class StoreRoutesTest extends TestCase
{
    public function testDirectLiveExportCannotReadAnUngrantedStore(): void
    {
        $report = $this->createMock(Report::class);
        $report->expects(self::never())->method('run');
        $raw = $this->raw(403);
        $context = $this->context(['store_id' => '2'], $raw);
        $export = new Export($context, $report, new Csv(), new NullLogger(), $this->createStub(ExportLog::class), $this->access());
        self::assertSame($raw, $export->execute());
    }

    public function testMissingRuntimeAccessDependencyFailsClosed(): void
    {
        $report = $this->createMock(Report::class);
        $report->expects(self::never())->method('run');
        $raw = $this->raw(403);
        $export = new Export($this->context(['store_id' => '1'], $raw), $report, new Csv(), new NullLogger(), $this->createStub(ExportLog::class));
        self::assertSame($raw, $export->execute());
    }

    public function testDirectLiveExportRejectsOverflowBeforeReadingFinancialData(): void
    {
        $report = $this->createMock(Report::class);
        $report->expects(self::never())->method('run');
        $raw = $this->raw(400);
        $context = $this->context(['store_id' => (string)PHP_INT_MAX . '0'], $raw);
        $export = new Export($context, $report, new Csv(), new NullLogger(), $this->createStub(ExportLog::class), $this->access());
        self::assertSame($raw, $export->execute());
    }

    public function testDirectSnapshotExportCannotReadAnUngrantedStore(): void
    {
        $book = $this->createMock(Book::class);
        $book->expects(self::never())->method('read');
        $book->expects(self::never())->method('csv');
        $raw = $this->raw(403);
        $context = $this->context(['store_id' => '2', 'id' => '10'], $raw);
        $export = new BookExport($context, $book, new NullLogger(), $this->createStub(ExportLog::class), $this->access());
        self::assertSame($raw, $export->execute());
    }

    public function testDirectCostPreviewCannotReadAnUngrantedStore(): void
    {
        $session = $this->createMock(PreviewState::class);
        $session->expects(self::once())->method('clear');
        $session->expects(self::never())->method('save');
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::never())->method('process');
        $context = $this->context(['mode' => 'single', 'store_id' => '2']);
        $preview = new Preview(
            $context,
            new Input(),
            $ledger,
            $session,
            $this->auth(),
            new NullLogger(),
            $this->access()
        );
        $preview->execute();
    }

    public function testARevokedGrantPreventsApprovalOfAnEarlierPreview(): void
    {
        $session = $this->createMock(PreviewState::class);
        $session->expects(self::once())->method('read')->with(42)->willReturn([
            'token' => 'valid-token', 'store_id' => 2,
            'rows' => [['category' => 'payment']],
            'result' => ['valid' => true, 'rows' => [['document_id' => 10, 'current_revision' => 0]]]
        ]);
        $session->expects(self::once())->method('clear');
        $session->expects(self::never())->method('save');
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::never())->method('process');
        $context = $this->context(['token' => 'valid-token', 'store_id' => '2']);
        $apply = new Apply(
            $context,
            $ledger,
            $session,
            $this->auth(),
            $this->stores(),
            new NullLogger(),
            $this->access()
        );
        $apply->execute();
    }

    public function testPreviewEditRevalidatesTheSavedStoreGrant(): void
    {
        $session = $this->createMock(PreviewState::class);
        $session->expects(self::once())->method('read')->with(42)->willReturn([
            'token' => 'valid-token', 'store_id' => 2,
            'form' => ['entry' => ['amount' => '100.00']]
        ]);
        $session->expects(self::never())->method('save');
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::never())->method('process');
        $context = $this->context(['mode' => 'edit', 'token' => 'valid-token']);
        $preview = new Preview(
            $context,
            new Input(),
            $ledger,
            $session,
            $this->auth(),
            new NullLogger(),
            $this->access()
        );
        $preview->execute();
    }

    public function testPeriodCloseCannotApproveAnUngrantedStore(): void
    {
        $period = $this->createMock(PeriodClose::class);
        $period->expects(self::never())->method('approve');
        $context = $this->context([
            'store_id' => '2', 'id' => '10', 'digest' => str_repeat('a', 64),
            'note' => 'Reviewed settlement', 'confirm' => '1'
        ]);
        $close = new Close(
            $context,
            $period,
            $this->auth(),
            new NullLogger(),
            $this->access(),
            $this->createStub(\KramKit\ProfitMarginReports\Model\Job\Queue::class)
        );
        $close->execute();
    }

    /**
     * @param int $status
     */
    private function raw(int $status): Raw
    {
        $raw = $this->createMock(Raw::class);
        $raw->method('setHeader')->willReturnSelf();
        $raw->method('setContents')->willReturnSelf();
        $raw->expects(self::once())->method('setHttpResponseCode')->with($status)->willReturnSelf();
        return $raw;
    }

    /**
     * @param array $values
     * @param Raw|null $raw
     */
    private function context(array $values, ?Raw $raw = null): Context
    {
        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $values[$key] ?? $default
        );
        $request->method('getPostValue')->willReturnCallback(
            static fn (string $key): mixed => $values[$key] ?? null
        );
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(true);
        $messages = $raw === null
            ? $this->createMock(ManagerInterface::class)
            : $this->createStub(ManagerInterface::class);
        if ($raw === null) {
            $messages->expects(self::once())->method('addErrorMessage');
        }
        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $redirect->method('setHeader')->willReturnSelf();
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);
        $factory = $this->createStub(ResultFactory::class);
        if ($raw !== null) {
            $factory->method('create')->willReturn($raw);
        }
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getAuthorization')->willReturn($authorization);
        $context->method('getMessageManager')->willReturn($messages);
        $context->method('getResultFactory')->willReturn($factory);
        $context->method('getResultRedirectFactory')->willReturn($redirectFactory);
        return $context;
    }

    private function access(): StoreAccess
    {
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('getConfigData')->willReturn([StoreAccess::CONFIG_KEY => [42 => [1]]]);
        return new StoreAccess($deployment, $this->auth(), $this->stores());
    }

    private function auth(): Session
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(42);
        $auth = $this->createStub(Session::class);
        $auth->method('__call')->willReturn($user);
        return $auth;
    }

    private function stores(): StoreManagerInterface
    {
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([
            1 => $this->createStub(StoreInterface::class), 2 => $this->createStub(StoreInterface::class)
        ]);
        return $stores;
    }
}

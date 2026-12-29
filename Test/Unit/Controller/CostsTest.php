<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Controller;

use KramKit\ProfitMarginReports\Controller\Adminhtml\Costs\Apply;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Costs\Index;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Costs\Preview;
use KramKit\ProfitMarginReports\Model\Cost\Input;
use KramKit\ProfitMarginReports\Model\Cost\Ledger;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Backend\Model\View\Result\RedirectFactory;
use KramKit\ProfitMarginReports\Model\Cost\PreviewState;
use Magento\Framework\App\Request\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Phrase;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

class CostsTest extends TestCase
{
    public function testMixedBatchRequiresHistoricalCostApproval(): void
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => in_array($resource, [
                'KramKit_ProfitMarginReports::view', Index::ADMIN_RESOURCE, Apply::ADMIN_RESOURCE
            ], true)
        );
        $request = $this->createStub(Http::class);
        $request->method('getPostValue')->willReturnCallback(
            static fn (string $name): string => ['token' => 'valid-token', 'store_id' => '1'][$name]
        );
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')->with('kkprofit/costs/index')->willReturnSelf();
        $factory = $this->createStub(RedirectFactory::class);
        $factory->method('create')->willReturn($redirect);
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addErrorMessage')->with(self::callback(
            static fn (Phrase $message): bool => $message->getText() === 'Historical unit costs require additional approval access.'
        ));
        $context = $this->createStub(Context::class);
        $context->method('getAuthorization')->willReturn($authorization);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultRedirectFactory')->willReturn($factory);
        $context->method('getMessageManager')->willReturn($messages);

        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(42);
        $auth = $this->createStub(AuthSession::class);
        $auth->method('__call')->willReturn($user);
        $session = $this->createMock(PreviewState::class);
        $session->expects(self::once())->method('read')->with(42)->willReturn([
            'token' => 'valid-token', 'store_id' => 1,
            'rows' => [['category' => 'shipping'], ['category' => 'unit_cost']],
            'result' => ['valid' => true, 'rows' => [
                ['document_id' => 1, 'current_revision' => 0],
                ['document_id' => 2, 'current_revision' => 0]
            ]]
        ]);
        $session->expects(self::never())->method('save');
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::never())->method('process');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::never())->method('getStore');
        $controller = new Apply($context, $ledger, $session, $auth, $stores, new NullLogger());
        self::assertTrue((new ReflectionMethod($controller, '_isAllowed'))->invoke($controller));
        self::assertSame($redirect, $controller->execute());
    }

    #[DataProvider('grants')]
    public function testAccessRequiresEveryResource(
        array $grants,
        bool $canPreview,
        bool $canApply
    ): void {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => in_array($resource, $grants, true)
        );
        $context = $this->createStub(Context::class);
        $context->method('getAuthorization')->willReturn($authorization);
        $ledger = $this->createStub(Ledger::class);
        $session = $this->createStub(PreviewState::class);
        $auth = $this->createStub(AuthSession::class);
        $stores = $this->createStub(StoreManagerInterface::class);
        $logger = new NullLogger();
        $controllers = [
            [new Index($context), $canPreview],
            [
                new Preview($context, $this->createStub(Input::class), $ledger, $session, $auth, $logger),
                $canPreview
            ],
            [new Apply($context, $ledger, $session, $auth, $stores, $logger), $canApply]
        ];
        foreach ($controllers as [$controller, $expected]) {
            $method = new ReflectionMethod($controller, '_isAllowed');
            self::assertSame($expected, $method->invoke($controller));
        }
    }

    public static function grants(): array
    {
        $view = 'KramKit_ProfitMarginReports::view';
        $import = Index::ADMIN_RESOURCE;
        $approve = Apply::ADMIN_RESOURCE;
        return [
            'none' => [[], false, false],
            'view' => [[$view], false, false],
            'import' => [[$import], false, false],
            'approve' => [[$approve], false, false],
            'view and import' => [[$view, $import], true, false],
            'view and approve' => [[$view, $approve], false, false],
            'import and approve' => [[$import, $approve], false, false],
            'all' => [[$view, $import, $approve], true, true]
        ];
    }
}

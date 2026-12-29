<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Controller\Adminhtml\Costs;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Access\StoreAccess;
use KramKit\ProfitMarginReports\Model\Cost\Ledger;
use KramKit\ProfitMarginReports\Model\Cost\PreviewState;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Apply extends Action implements HttpPostActionInterface
{
    public const CORRECT_RESOURCE = 'KramKit_ProfitMarginReports::correct';
    public const ADMIN_RESOURCE = 'KramKit_ProfitMarginReports::approve';

    /**
     * @param Context $context
     * @param Ledger $ledger
     * @param PreviewState $session
     * @param AuthSession $auth
     * @param StoreManagerInterface $stores
     * @param LoggerInterface $logger
     * @param StoreAccess|null $storeAccess
     */
    public function __construct(
        Context $context,
        private readonly Ledger $ledger,
        private readonly PreviewState $session,
        private readonly AuthSession $auth,
        private readonly StoreManagerInterface $stores,
        private readonly LoggerInterface $logger,
        private readonly ?StoreAccess $storeAccess = null
    ) {
        parent::__construct($context);
    }

    /**
     * Approval requires all three resources.
     */
    protected function _isAllowed(): bool
    {
        return parent::_isAllowed()
            && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE)
            && $this->_authorization->isAllowed('KramKit_ProfitMarginReports::view');
    }

    /**
     * Apply only the server-side rows from the current preview.
     */
    public function execute(): Redirect
    {
        /** @var Redirect $redirect */
        $redirect = $this->resultRedirectFactory->create();
        $redirect->setPath('kkprofit/costs/index');
        /** @var \Magento\Framework\App\Request\Http $request */
        $request = $this->getRequest();
        $token = $request->getPostValue('token');
        $store = $request->getPostValue('store_id');
        $actorId = (int)$this->auth->getUser()?->getId();
        $pending = $this->session->read($actorId);
        if (!is_string($token) || !is_string($store)
            || empty($pending['token']) || !hash_equals($pending['token'], $token)
            || !preg_match('/^[1-9][0-9]*$/D', $store) || (int)$store !== ($pending['store_id'] ?? null)
            || empty($pending['result']['valid'])
        ) {
            $this->messageManager->addErrorMessage(__('This preview has expired or changed. Preview the costs again.'));
            return $redirect;
        }

        if (in_array('unit_cost', array_column($pending['rows'], 'category'), true)
            && !$this->_authorization->isAllowed(self::CORRECT_RESOURCE)
        ) {
            $this->messageManager->addErrorMessage(__('Historical unit costs require additional approval access.'));
            return $redirect;
        }

        try {
            if ($this->storeAccess === null) {
                throw new LocalizedException(__('Store access configuration is unavailable.'));
            }
            $this->storeAccess->requireStore($store);
        } catch (InvalidArgumentException | LocalizedException $error) {
            $this->session->clear();
            $this->messageManager->addErrorMessage($error->getMessage());
            return $redirect;
        }

        // Consume the token before attempting the write, including when the write fails.
        $this->session->save([
            'actor' => $actorId,
            'store_id' => (int)$store,
            'form' => $pending['form'] ?? [],
            'token' => ''
        ]);
        try {
            if (!(int)$this->stores->getStore((int)$store)->getId()
                || count($pending['rows']) !== count($pending['result']['rows'])
            ) {
                throw new InvalidArgumentException((string)__('Preview the costs again.'));
            }
            $rows = $pending['rows'];
            foreach ($rows as $index => &$row) {
                $preview = $pending['result']['rows'][$index] ?? [];
                if (!isset($preview['document_id'], $preview['current_revision'])) {
                    throw new InvalidArgumentException((string)__('Preview the costs again.'));
                }
                $row['expected_id'] = (int)$preview['document_id'];
                $row['expected_revision'] = (int)$preview['current_revision'];
                $row['expected_line'] = $preview['line_snapshot'] ?? null;
            }
            unset($row);
            $result = $this->ledger->process((int)$store, $rows, true, 'admin:' . $actorId);
            if (empty($result['applied'])) {
                $this->messageManager->addErrorMessage(
                    __('The costs were not applied. The data may have changed. Preview the costs again.')
                );
            } else {
                $this->session->clear();
                $this->messageManager->addSuccessMessage(__('The actual costs were applied.'));
            }
        } catch (InvalidArgumentException | LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Cost approval failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('Unable to apply costs. Check the application logs.'));
        }
        return $redirect;
    }
}

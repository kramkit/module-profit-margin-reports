<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Controller\Adminhtml\Book;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Access\StoreAccess;
use KramKit\ProfitMarginReports\Model\Index\PeriodClose;
use KramKit\ProfitMarginReports\Model\Job\Queue;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Close extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProfitMarginReports::close';

    /**
     * @param Context $context
     * @param PeriodClose $periodClose
     * @param AuthSession $auth
     * @param LoggerInterface $logger
     * @param StoreAccess $storeAccess
     * @param Queue $queue
     */
    public function __construct(
        Context $context,
        private readonly PeriodClose $periodClose,
        private readonly AuthSession $auth,
        private readonly LoggerInterface $logger,
        private readonly StoreAccess $storeAccess,
        private readonly Queue $queue
    ) {
        parent::__construct($context);
    }

    /**
     * Financial approval also requires report visibility.
     */
    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    /**
     * Approve only the explicitly reviewed digest, subject to source revalidation.
     */
    public function execute(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create();
        $redirect->setHeader('Cache-Control', 'private, no-store', true);
        $redirect->setPath('kkprofit/book/index');
        try {
            /** @var \Magento\Framework\App\Request\Http $request */
            $request = $this->getRequest();
            $store = $request->getPostValue('store_id');
            $id = $request->getPostValue('id');
            $digest = $request->getPostValue('digest');
            $note = $request->getPostValue('note');
            $actor = (int)$this->auth->getUser()?->getId();
            if (!is_string($store) || !preg_match('/^[1-9][0-9]*$/D', $store)
                || !is_string($id) || !preg_match('/^[1-9][0-9]*$/D', $id)
                || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)
                || !is_string($note) || trim($note) === '' || mb_strlen($note) > 255
                || $request->getPostValue('confirm') !== '1' || $actor < 1
            ) {
                throw new InvalidArgumentException((string)__(
                    'Review the period, provide a note and explicitly confirm financial approval.'
                ));
            }
            $this->storeAccess->requireStore($store);
            $redirect->setPath('kkprofit/book/index', ['store_id' => (int)$store, 'id' => (int)$id]);
            if ($request->getPostValue('background') === '1') {
                $job = $this->queue->close((int)$store, (int)$id, $digest, 'admin:' . $actor, trim($note));
                $this->messageManager->addSuccessMessage(__(
                    'Approval job #%1 is queued. Check its result before treating this period as closed.',
                    $job['job_id']
                ));
                return $redirect;
            }
            $this->periodClose->approve((int)$store, (int)$id, $digest, 'admin:' . $actor, trim($note));
            $this->messageManager->addSuccessMessage(__('The financial period was closed.'));
        } catch (InvalidArgumentException | LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Financial period approval failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__(
                'Unable to close this period. Reload the snapshot and review its evidence before trying again.'
            ));
        }
        return $redirect;
    }
}

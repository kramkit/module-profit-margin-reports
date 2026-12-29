<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Controller\Adminhtml\Book;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Access\StoreAccess;
use KramKit\ProfitMarginReports\Model\Job\Queue;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

/** Schedule work without holding an Admin request open for the financial calculation. */
class Schedule extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProfitMarginReports::build';

    /**
     * @param Context $context
     * @param Queue $queue
     * @param StoreAccess $access
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly Queue $queue,
        private readonly StoreAccess $access,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * A job operator must also have access to financial reports.
     */
    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    /**
     * Only builds and refreshes are accepted here. Closing uses separate authorization.
     */
    public function execute(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create();
        $redirect->setPath('kkprofit/book/index');
        try {
            /** @var \Magento\Framework\App\Request\Http $request */
            $request = $this->getRequest();
            $store = $this->access->requireStore($request->getPostValue('store_id'));
            $redirect->setPath('kkprofit/book/index', ['store_id' => $store]);
            $mode = $request->getPostValue('operation');
            $from = $request->getPostValue('from');
            $to = $request->getPostValue('to');
            $id = $request->getPostValue('id');
            if ($mode === 'build' && is_string($from) && is_string($to)) {
                $job = $this->queue->build($store, $from, $to);
            } elseif ($mode === 'refresh' && is_string($id) && (int)$id > 0 && (string)(int)$id === $id) {
                $job = $this->queue->refresh($store, (int)$id);
            } else {
                throw new InvalidArgumentException((string)__('Select a period or an existing snapshot.'));
            }
            $this->messageManager->addSuccessMessage(__('Report job #%1 is in the queue.', $job['job_id']));
        } catch (InvalidArgumentException | LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Report job submission failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('Unable to queue the report. Check recent jobs first.'));
        }
        return $redirect;
    }
}

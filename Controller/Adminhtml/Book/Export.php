<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Controller\Adminhtml\Book;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Access\ExportLog;
use KramKit\ProfitMarginReports\Model\Access\StoreAccess;
use KramKit\ProfitMarginReports\Model\Index\Book;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\AuthorizationException;
use Psr\Log\LoggerInterface;

class Export extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProfitMarginReports::export';

    /**
     * @param Context $context
     * @param Book $book
     * @param LoggerInterface $logger
     * @param ExportLog $exports
     * @param StoreAccess $storeAccess
     */
    public function __construct(
        Context $context,
        private readonly Book $book,
        private readonly LoggerInterface $logger,
        private readonly ExportLog $exports,
        private readonly StoreAccess $storeAccess
    ) {
        parent::__construct($context);
    }

    /**
     * Export requires both export and view permissions.
     */
    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    /**
     * Export the selected page. The CLI streams all pages.
     */
    public function execute(): Raw
    {
        /** @var Raw $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_RAW);
        $result->setHeader('Cache-Control', 'private, no-store', true);
        $result->setHeader('X-Content-Type-Options', 'nosniff', true);
        try {
            $store = $this->parameter('store_id');
            $id = $this->parameter('id');
            $after = $this->parameter('after') ?: '0';
            $group = $this->parameter('group') ?: 'day';
            $sku = $this->parameter('sku');
            if (!preg_match('/^[1-9][0-9]*$/D', $store) || !preg_match('/^[1-9][0-9]*$/D', $id)
                || !preg_match('/^(0|[1-9][0-9]*)$/D', $after)
                || !in_array($group, ['day', 'sku'], true) || mb_strlen($sku) > 255
            ) {
                throw new InvalidArgumentException((string)__('Check the snapshot selection and filters.'));
            }
            $this->storeAccess->requireStore($store);
            $report = $this->book->read((int)$store, (int)$id, $group, (int)$after, $sku);
            $content = $this->book->csv($report);
            $this->exports->record(
                (int)$store,
                $this->storeAccess->actor(),
                (int)$id,
                compact('group', 'after', 'sku'),
                $content
            );
            return $result->setHeader('Content-Type', 'text/csv; charset=UTF-8', true)
                ->setHeader('Content-Disposition', 'attachment; filename="financial-period-page.csv"', true)
                ->setContents($content);
        } catch (AuthorizationException $error) {
            return $result->setHttpResponseCode(403)->setHeader('Content-Type', 'text/plain; charset=UTF-8', true)
                ->setContents($error->getMessage());
        } catch (InvalidArgumentException | LocalizedException $error) {
            return $result->setHttpResponseCode(400)->setHeader('Content-Type', 'text/plain; charset=UTF-8', true)
                ->setContents($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Financial period export failed.', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setHeader('Content-Type', 'text/plain; charset=UTF-8', true)
                ->setContents((string)__('Unable to export this page. Check the application logs.'));
        }
    }

    /**
     * Read scalar export filters only.
     *
     * @param string $name
     */
    private function parameter(string $name): string
    {
        $value = $this->getRequest()->getParam($name, '');
        if (!is_string($value)) {
            throw new InvalidArgumentException((string)__('Check the snapshot selection and filters.'));
        }
        return $value;
    }
}

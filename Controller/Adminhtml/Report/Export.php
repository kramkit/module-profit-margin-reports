<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Controller\Adminhtml\Report;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Access\ExportLog;
use KramKit\ProfitMarginReports\Model\Access\StoreAccess;
use KramKit\ProfitMarginReports\Model\Csv;
use KramKit\ProfitMarginReports\Model\Report;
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
     * Initialize the report export controller.
     *
     * @param Context $context
     * @param Report $report
     * @param Csv $csv
     * @param LoggerInterface $logger
     * @param ExportLog $exports
     * @param StoreAccess|null $storeAccess
     */
    public function __construct(
        Context $context,
        private readonly Report $report,
        private readonly Csv $csv,
        private readonly LoggerInterface $logger,
        private readonly ExportLog $exports,
        private readonly ?StoreAccess $storeAccess = null
    ) {
        parent::__construct($context);
    }

    /**
     * Require both export and report access.
     */
    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    /**
     * Generate a private CSV response.
     */
    public function execute(): Raw
    {
        /** @var Raw $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_RAW);
        $result->setHeader('Cache-Control', 'private, no-store', true);
        $result->setHeader('X-Content-Type-Options', 'nosniff', true);
        try {
            $store = $this->filter('store_id');
            if (!preg_match('/^[1-9][0-9]*$/D', $store)) {
                throw new InvalidArgumentException((string)__('Select an existing store view.'));
            }
            if ($this->storeAccess === null) {
                throw new AuthorizationException(__('Store access configuration is unavailable.'));
            }
            $this->storeAccess->requireStore($store);
            $data = $this->report->run(
                (int)$store,
                $this->filter('from'),
                $this->filter('to'),
                $this->filter('group'),
                $this->filter('returns'),
                $this->filter('sku'),
                $this->filter('order'),
                $this->filter('target')
            );
            $content = $this->csv->render($data);
            $filters = [];
            foreach (['from', 'to', 'group', 'returns', 'sku', 'order', 'target'] as $name) {
                $filters[$name] = $this->filter($name);
            }
            $this->exports->record((int)$store, $this->storeAccess->actor(), null, $filters, $content);
        } catch (AuthorizationException $error) {
            return $result->setHttpResponseCode(403)->setHeader('Content-Type', 'text/plain; charset=UTF-8', true)
                ->setContents($error->getMessage());
        } catch (LocalizedException | InvalidArgumentException $error) {
            return $result->setHttpResponseCode(400)->setHeader('Content-Type', 'text/plain; charset=UTF-8', true)
                ->setContents($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Profit export failed.', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setHeader('Content-Type', 'text/plain; charset=UTF-8', true)
                ->setContents((string)__('Unable to export this report. Check the application logs.'));
        }

        $filename = 'profit-' . $store . '-' . $data['from'] . '-' . $data['to'] . '.csv';
        return $result->setHeader('Content-Type', 'text/csv; charset=UTF-8', true)
            ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"', true)
            ->setContents($content);
    }

    /**
     * Read a string report filter.
     *
     * @param string $name
     */
    private function filter(string $name): string
    {
        $value = $this->getRequest()->getParam($name, '');
        if (!is_string($value)) {
            throw new InvalidArgumentException((string)__('Check the report filters.'));
        }
        return $value;
    }
}

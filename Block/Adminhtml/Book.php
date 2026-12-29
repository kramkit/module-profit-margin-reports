<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Block\Adminhtml;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Access\StoreAccess;
use KramKit\ProfitMarginReports\Model\Index\Book as IndexedBook;
use KramKit\ProfitMarginReports\Model\Job\Queue;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Book extends Template
{
    /**
     * @param Context $context
     * @param IndexedBook $book
     * @param LoggerInterface $logger
     * @param StoreAccess $storeAccess
     * @param Queue $queue
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly IndexedBook $book,
        private readonly LoggerInterface $logger,
        private readonly StoreAccess $storeAccess,
        private readonly Queue $queue,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Load a bounded, store-scoped snapshot and its immutable rows.
     */
    public function screen(): array
    {
        $stores = $this->storeAccess->stores();
        $store = 0;
        $screen = [
            'stores' => $stores, 'store_id' => $store, 'history' => [], 'report' => null, 'error' => '',
            'can_close' => $this->getAuthorization()->isAllowed('KramKit_ProfitMarginReports::close'),
            'can_export' => $this->getAuthorization()->isAllowed('KramKit_ProfitMarginReports::export'),
            'can_build' => $this->getAuthorization()->isAllowed('KramKit_ProfitMarginReports::build'),
            'jobs' => [], 'changes' => [], 'eligible' => false
        ];
        try {
            $store = $this->storeAccess->select($this->getRequest()->getParam('store_id'));
            $screen['store_id'] = $store;
            $screen['jobs'] = array_slice($this->queue->recent($store), 0, 8);
            $screen['history'] = $this->book->recent($store);
            $id = $this->parameter('id');
            if ($id === '') {
                return $screen;
            }
            $after = $this->parameter('after');
            $group = $this->parameter('group') ?: 'day';
            if (!preg_match('/^[1-9][0-9]*$/D', $id)
                || ($after !== '' && !preg_match('/^(0|[1-9][0-9]*)$/D', $after))
                || !in_array($group, ['day', 'sku'], true)
                || mb_strlen($this->parameter('sku')) > 255
            ) {
                throw new InvalidArgumentException((string)__('Check the snapshot selection and filters.'));
            }
            $screen['report'] = $this->book->read($store, (int)$id, $group, (int)$after, $this->parameter('sku'));
            $edition = $screen['report']['edition'];
            if ($edition['parent_id'] !== null) {
                $screen['changes'] = $this->book->difference($store, $edition['parent_id'], (int)$id)['changes'];
            }
            $today = (new \DateTimeImmutable('now', new \DateTimeZone($edition['timezone'])))->format('Y-m-d');
            $screen['eligible'] = $edition['state'] === 'ready' && $edition['to_day'] < $today;
        } catch (InvalidArgumentException | LocalizedException $error) {
            $screen['error'] = $error->getMessage();
        } catch (\Throwable $error) {
            $this->logger->error('Financial period display failed.', ['exception' => $error]);
            $screen['error'] = (string)__('Unable to load financial periods. Check the application logs.');
        }
        return $screen;
    }

    /**
     * Build a local URL with an explicit allowlist of non-financial filters.
     *
     * @param string $action
     * @param array $parameters
     */
    public function actionUrl(string $action = 'index', array $parameters = []): string
    {
        return $this->getUrl('kkprofit/book/' . $action, ['_query' => array_intersect_key(
            $parameters,
            array_flip(['store_id', 'id', 'group', 'after', 'sku'])
        )]);
    }

    /**
     * Keep live reporting and reconciliation navigation local.
     *
     * @param string $page
     */
    public function relatedUrl(string $page): string
    {
        return $this->getUrl('kkprofit/' . ($page === 'sync' ? 'sync' : 'report') . '/index');
    }

    /**
     * Translate stored state codes.
     *
     * @param string $state
     */
    public function stateLabel(string $state): \Magento\Framework\Phrase
    {
        return match ($state) {
            'ready' => __('Ready for review'),
            'incomplete' => __('Incomplete evidence'),
            'closed' => __('Closed'),
            default => __('Unknown')
        };
    }

    /**
     * Translate the operation and outcome stored by the worker.
     *
     * @param string $value
     */
    public function jobLabel(string $value): \Magento\Framework\Phrase
    {
        return match ($value) {
            'build' => __('Build'), 'refresh' => __('Refresh'), 'close' => __('Close'),
            'queued' => __('Queued'), 'running' => __('Running'), 'succeeded' => __('Complete'),
            'failed' => __('Failed'), 'canceled' => __('Canceled'),
            'report_rejected' => __('Review the report inputs and reconciliation.'),
            'interrupted' => __('The worker stopped. Review the job before retrying.'),
            'execution_error' => __('Check the application logs.'),
            default => __('Unknown')
        };
    }

    /**
     * Read scalar filters only.
     *
     * @param string $name
     */
    private function parameter(string $name): string
    {
        $value = $this->getRequest()->getParam($name, '');
        return is_string($value) || is_int($value) ? (string)$value : '';
    }
}

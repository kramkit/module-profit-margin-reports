<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Block\Adminhtml;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Controller\Adminhtml\Costs\Apply;
use KramKit\ProfitMarginReports\Model\Access\StoreAccess;
use KramKit\ProfitMarginReports\Model\Cost\Input;
use KramKit\ProfitMarginReports\Model\Cost\PreviewState;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;

class Costs extends Template
{
    /**
     * @param Context $context
     * @param PreviewState $session
     * @param AuthSession $auth
     * @param StoreAccess $storeAccess
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly PreviewState $session,
        private readonly AuthSession $auth,
        private readonly StoreAccess $storeAccess,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Prepare the store selector, entry fields and operator's current preview.
     */
    public function screen(): array
    {
        $stores = $this->storeAccess->stores();
        $actorId = (int)$this->auth->getUser()?->getId();
        $pending = $this->session->read($actorId);
        if (!isset($stores[$pending['store_id'] ?? 0])) {
            $pending = [];
        }

        $requestedStore = $this->parameter('store_id');
        if ($requestedStore !== '' || $this->parameter('document') !== '' || $this->parameter('type') !== ''
            || $this->parameter('category') !== '' || $this->parameter('currency') !== ''
            || $this->parameter('line') !== ''
        ) {
            $pending = [];
        }
        try {
            $storeId = $this->storeAccess->select(
                $this->getRequest()->getParam('store_id', $pending['store_id'] ?? null)
            );
        } catch (InvalidArgumentException | LocalizedException $error) {
            return [
                'stores' => $stores, 'store_id' => 0, 'error' => $error->getMessage(),
                'entry' => array_fill_keys(Input::FIELDS, ''), 'csv' => '', 'mode' => 'single',
                'result' => null, 'rows' => [], 'token' => '', 'can_approve' => false, 'columns' => Input::FIELDS
            ];
        }
        $store = $stores[$storeId] ?? null;
        $today = $this->_localeDate->scopeDate($store)->format('Y-m-d');
        $category = $this->parameter('category');
        $allowed = ['shipping', 'payment', 'advertising', 'returns', 'recovery', 'unit_cost'];
        $category = in_array($category, $allowed, true) ? $category : 'shipping';
        $type = $this->parameter('type');
        $currency = $this->parameter('currency');
        if (!preg_match('/^[A-Z]{3}$/D', $currency)) {
            $currency = (string)$this->_scopeConfig->getValue(
                'currency/options/base',
                ScopeInterface::SCOPE_STORE,
                $storeId
            );
        }
        $entry = [
            'type' => in_array($type, ['invoice', 'creditmemo'], true) ? $type : 'invoice',
            'document' => mb_substr($this->parameter('document'), 0, 96),
            'order' => '',
            'shipment' => '',
            'transaction' => '',
            'category' => $category,
            'amount' => '',
            'currency' => $currency,
            'source' => '',
            'reference' => '',
            'revision' => '1',
            'allocation' => 'sales',
            'line' => in_array($category, ['recovery', 'unit_cost'], true) && ctype_digit($this->parameter('line'))
                ? $this->parameter('line') : '',
            'date' => $today,
            'action' => 'post',
            'note' => ''
        ];
        if (isset($pending['form']['entry']) && is_array($pending['form']['entry'])) {
            $entry = array_replace($entry, array_intersect_key($pending['form']['entry'], $entry));
        }
        $hasCorrections = in_array('unit_cost', array_column($pending['rows'] ?? [], 'category'), true);
        return [
            'stores' => $stores,
            'store_id' => $storeId,
            'entry' => $entry,
            'csv' => (string)($pending['form']['csv'] ?? ''),
            'mode' => (string)($pending['form']['mode'] ?? 'single'),
            'result' => $pending['result'] ?? null,
            'rows' => $pending['rows'] ?? [],
            'token' => (string)($pending['token'] ?? ''),
            'can_approve' => $this->getAuthorization()->isAllowed(Apply::ADMIN_RESOURCE)
                && (!$hasCorrections || $this->getAuthorization()->isAllowed(Apply::CORRECT_RESOURCE)),
            'columns' => Input::FIELDS
        ];
    }

    /**
     * Build a local admin URL without carrying entry data into the URL.
     *
     * @param string $action
     */
    public function actionUrl(string $action): string
    {
        return $this->getUrl('kkprofit/costs/' . $action);
    }

    /**
     * Build the report URL.
     */
    public function reportUrl(): string
    {
        return $this->getUrl('kkprofit/report/index');
    }

    /**
     * Read only scalar prefill parameters.
     *
     * @param string $name
     */
    private function parameter(string $name): string
    {
        $value = $this->getRequest()->getParam($name, '');
        return is_string($value) || is_int($value) ? (string)$value : '';
    }
}

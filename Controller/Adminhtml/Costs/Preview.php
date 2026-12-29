<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Controller\Adminhtml\Costs;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Access\StoreAccess;
use KramKit\ProfitMarginReports\Model\Cost\Input;
use KramKit\ProfitMarginReports\Model\Cost\Ledger;
use KramKit\ProfitMarginReports\Model\Cost\PreviewState;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Preview extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;
    // Leave space for the form, normalized data and the preview in Magento's Admin session.
    private const MAX_BYTES = 32768;
    private const MAX_ROWS = 50;

    /**
     * @param Context $context
     * @param Input $input
     * @param Ledger $ledger
     * @param PreviewState $session
     * @param AuthSession $auth
     * @param LoggerInterface $logger
     * @param StoreAccess|null $storeAccess
     */
    public function __construct(
        Context $context,
        private readonly Input $input,
        private readonly Ledger $ledger,
        private readonly PreviewState $session,
        private readonly AuthSession $auth,
        private readonly LoggerInterface $logger,
        private readonly ?StoreAccess $storeAccess = null
    ) {
        parent::__construct($context);
    }

    /**
     * Require both import and report access.
     */
    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('KramKit_ProfitMarginReports::view');
    }

    /**
     * Validate the submitted entry and save a short-lived, operator-bound preview.
     */
    public function execute(): Redirect
    {
        /** @var Redirect $redirect */
        $redirect = $this->resultRedirectFactory->create();
        $redirect->setPath('kkprofit/costs/index');
        $actorId = (int)$this->auth->getUser()?->getId();
        if ($actorId < 1) {
            $this->messageManager->addErrorMessage(__('Your administrator session has expired.'));
            return $redirect;
        }

        try {
            $mode = $this->parameter('mode');
            if ($mode === 'edit') {
                $pending = $this->session->read($actorId);
                $token = $this->parameter('token');
                if (empty($pending['token'])
                    || !hash_equals($pending['token'], $token)
                ) {
                    throw new InvalidArgumentException(
                        (string)__('This preview has expired or changed. Preview the costs again.')
                    );
                }
                if ($this->storeAccess === null) {
                    throw new LocalizedException(__('Store access configuration is unavailable.'));
                }
                $this->storeAccess->requireStore($pending['store_id'] ?? null);
                unset($pending['rows'], $pending['result']);
                $pending['token'] = '';
                $this->session->save($pending);
                return $redirect;
            }
            $this->session->clear();
            $store = $this->parameter('store_id');
            if ($this->storeAccess === null) {
                throw new LocalizedException(__('Store access configuration is unavailable.'));
            }
            $this->storeAccess->requireStore($store);
            if ($mode === 'csv') {
                $csv = $this->parameter('csv');
                if ($csv === '' || strlen($csv) > self::MAX_BYTES) {
                    throw new InvalidArgumentException((string)__('Paste up to 32 KiB or use the CLI.'));
                }
                $form = ['mode' => 'csv', 'csv' => $csv];
                $this->saveForm($actorId, (int)$store, $form);
                $rows = $this->input->parse($csv);
            } elseif ($mode === 'single') {
                /** @var \Magento\Framework\App\Request\Http $request */
                $request = $this->getRequest();
                $entry = $request->getPostValue('entry');
                if (!is_array($entry)) {
                    throw new InvalidArgumentException((string)__('Check the cost entry fields.'));
                }
                $clean = [];
                foreach (Input::FIELDS as $column) {
                    $value = $entry[$column] ?? '';
                    if (!is_string($value) || strlen($value) > 1024) {
                        throw new InvalidArgumentException((string)__('Check the cost entry fields.'));
                    }
                    $clean[$column] = $value;
                }
                $form = ['mode' => 'single', 'entry' => $clean];
                $this->saveForm($actorId, (int)$store, $form);
                $rows = [$this->input->normalize($clean)];
            } else {
                throw new InvalidArgumentException((string)__('Select an entry method.'));
            }
            if (!$rows || count($rows) > self::MAX_ROWS) {
                throw new InvalidArgumentException((string)__('Preview up to 50 entries in Admin or use the CLI.'));
            }
            $result = $this->ledger->process((int)$store, $rows, false, 'admin:' . $actorId);
            $token = !empty($result['valid']) ? bin2hex(random_bytes(32)) : '';
            $this->session->save([
                'actor' => $actorId,
                'store_id' => (int)$store,
                'token' => $token,
                'form' => $form,
                'rows' => $rows,
                'result' => $result
            ]);
        } catch (InvalidArgumentException | LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Cost preview failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('Unable to preview costs. Check the application logs.'));
        }
        return $redirect;
    }

    /**
     * Keep submitted values available for correction after a validation error.
     *
     * @param int $actorId
     * @param int $storeId
     * @param array $form
     */
    private function saveForm(int $actorId, int $storeId, array $form): void
    {
        $this->session->save([
            'actor' => $actorId,
            'store_id' => $storeId,
            'form' => $form,
            'token' => ''
        ]);
    }

    /**
     * Read a bounded scalar POST field.
     *
     * @param string $name
     */
    private function parameter(string $name): string
    {
        /** @var \Magento\Framework\App\Request\Http $request */
        $request = $this->getRequest();
        $value = $request->getPostValue($name);
        if (!is_string($value)) {
            throw new InvalidArgumentException((string)__('Check the cost entry fields.'));
        }
        return $value;
    }
}

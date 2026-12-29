<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Cost;

use Magento\Backend\Model\Session;

/** Keep the operator's most recent preview private and short-lived. */
class PreviewState
{
    private const KEY = 'kramkit_profit_cost_preview';
    private const LIFETIME = 900;

    /**
     * Use Magento's backend session storage.
     *
     * @param Session $session
     */
    public function __construct(private readonly Session $session)
    {
    }

    /**
     * Read a preview only for the current operator.
     *
     * @param int $actor
     */
    public function read(int $actor): array
    {
        $preview = $this->session->getData(self::KEY);
        if (!$preview || !is_array($preview) || $actor < 1 || $actor !== ($preview['actor'] ?? null)
            || ($preview['expires'] ?? 0) <= time()
        ) {
            $this->clear();
            return [];
        }
        return $preview;
    }

    /**
     * Magento forwards storage writes through SessionManager's magic methods.
     *
     * @param array $preview
     */
    public function save(array $preview): void
    {
        $preview['expires'] = time() + self::LIFETIME;
        $this->session->__call('setData', [self::KEY, $preview]);
    }

    /**
     * Remove the token and any saved cost records.
     */
    public function clear(): void
    {
        $this->session->getData(self::KEY, true);
    }
}

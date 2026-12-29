<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Access;

use InvalidArgumentException;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Store\Model\StoreManagerInterface;

/** Deployment-owned store grants supplement, but never replace, Magento Admin ACL permissions. */
class StoreAccess
{
    public const CONFIG_KEY = 'kramkit_profit_admin_stores';

    /**
     * @param DeploymentConfig $deployment
     * @param Session $auth
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly DeploymentConfig $deployment,
        private readonly Session $auth,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Return the authenticated identity for an authorized Admin export.
     */
    public function actor(): int
    {
        return (int)$this->auth->getUser()?->getId();
    }

    /**
     * Return only existing non-Admin store views visible to the current authenticated administrator.
     *
     * An absent configuration key preserves the existing all-store policy. Any invalid configured
     * grant, including a removed store, denies access until the deployment configuration is repaired.
     */
    public function stores(): array
    {
        $actor = $this->auth->getUser()?->getId();
        if (!$this->positiveId($actor)) {
            return [];
        }
        $stores = $this->storeManager->getStores();
        unset($stores[0]);
        $configuration = $this->deployment->getConfigData();
        if (!is_array($configuration)) {
            return [];
        }
        if (!array_key_exists(self::CONFIG_KEY, $configuration)) {
            return $stores;
        }
        $mapping = $configuration[self::CONFIG_KEY];
        if (!is_array($mapping)) {
            return [];
        }
        foreach ($mapping as $userId => $grants) {
            if (!is_int($userId) || $userId < 1 || !is_array($grants) || !array_is_list($grants)) {
                return [];
            }
            $seen = [];
            foreach ($grants as $storeId) {
                if (!is_int($storeId) || $storeId < 1 || !isset($stores[$storeId]) || isset($seen[$storeId])) {
                    return [];
                }
                $seen[$storeId] = true;
            }
        }
        return array_intersect_key($stores, array_flip($mapping[(int)$actor] ?? []));
    }

    /**
     * Select the first accessible store only when no explicit store parameter was supplied.
     *
     * @param mixed $requested
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function select(mixed $requested): int
    {
        if ($requested !== null) {
            return $this->requireStore($requested);
        }
        $store = array_key_first($this->stores());
        if ($store === null) {
            throw new AuthorizationException(__('You do not have access to a report store view.'));
        }
        return (int)$store;
    }

    /**
     * Revalidate the exact store on every financial read, preview, export and write.
     *
     * @param mixed $storeId
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function requireStore(mixed $storeId): int
    {
        if (!$this->positiveId($storeId)) {
            throw new InvalidArgumentException((string)__('Select an existing store view.'));
        }
        $id = (int)$storeId;
        if (!isset($this->stores()[$id])) {
            throw new AuthorizationException(__('You do not have access to this report store view.'));
        }
        return $id;
    }

    /**
     * Reject coercion, leading zeroes, Admin store zero, overflow and non-scalar request values.
     *
     * @param mixed $value
     */
    private function positiveId(mixed $value): bool
    {
        return (is_int($value) && $value > 0)
            || (is_string($value) && preg_match('/^[1-9][0-9]*$/D', $value)
                && (string)(int)$value === $value);
    }
}

<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Index;

use InvalidArgumentException;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Statement\Pdo\Mysql;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;

/** Keep report editions, ledger evidence and approval on one sales connection. */
class Storage
{
    /**
     * @param ResourceConnection $resources
     * @param StoreManagerInterface $stores
     * @param ScopeConfigInterface $config
     */
    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $config
    ) {
    }

    /**
     * Validate the store before reading its financial history.
     *
     * @param int $store
     */
    public function timezone(int $store): string
    {
        if ($store < 1 || !isset($this->stores->getStores()[$store])) {
            throw new InvalidArgumentException((string)__('Select an existing store view.'));
        }
        return (string)$this->config->getValue('general/locale/timezone', ScopeInterface::SCOPE_STORE, $store);
    }

    /**
     * Use the same adapter as the cost ledger.
     */
    public function db(): AdapterInterface
    {
        return $this->resources->getConnection('sales');
    }

    /**
     * Resolve prefixed module tables.
     *
     * @param string $suffix
     */
    public function table(string $suffix): string
    {
        return $this->resources->getTableName('kramkit_profit_' . $suffix, 'sales');
    }

    /**
     * Publish all rows at commit or none at all. Standalone workers pin an InnoDB read view.
     *
     * @param callable $work
     * @param int|null $writerStore Serialize approvals and receipts with other ledger writers.
     */
    public function atomic(callable $work, ?int $writerStore = null): array
    {
        /** @var \Magento\Framework\DB\Adapter\Pdo\Mysql $db */
        $db = $this->db();
        $statement = $db->getStatementClass();
        if (!in_array($statement, [Mysql::class, TransactionalStatement::class], true)) {
            throw new \RuntimeException('Financial reports require the standard Magento sales adapter.');
        }
        $nested = $db->getTransactionLevel() > 0;
        if ($nested) {
            $db->query('SAVEPOINT kk_profit_book');
        } else {
            $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $db->beginTransaction();
        }
        try {
            $db->setStatementClass(TransactionalStatement::class);
            if ($writerStore !== null) {
                $db->insertOnDuplicate($this->table('cost_lock'), ['store_id' => $writerStore], ['store_id']);
            }
            $result = $work();
            if ($nested) {
                $db->query('RELEASE SAVEPOINT kk_profit_book');
            } else {
                $db->commit();
            }
            return $result;
        } catch (Throwable $error) {
            if ($nested) {
                $db->query('ROLLBACK TO SAVEPOINT kk_profit_book');
                $db->query('RELEASE SAVEPOINT kk_profit_book');
            } elseif ($db->getTransactionLevel() > 0) {
                $db->rollBack();
            }
            throw $error;
        } finally {
            $db->setStatementClass($statement);
        }
    }
}

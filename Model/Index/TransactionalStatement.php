<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Index;

use Magento\Framework\DB\Statement\Pdo\Mysql;
use RuntimeException;

/** Prevent the sales adapter from replaying a report statement in autocommit after a reconnect. */
class TransactionalStatement extends Mysql
{
    /**
     * Magento may prepare the same query again on a new session. That session has no report transaction.
     *
     * @param string $sql
     * @return void
     */
    protected function _prepare($sql)
    {
        $connection = $this->_adapter->getConnection();
        if (!$connection instanceof \PDO || !$connection->inTransaction()) {
            throw new RuntimeException('The report lost its sales transaction. Run the operation again.');
        }
        parent::_prepare($sql);
    }
}

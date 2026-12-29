<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync;

use RuntimeException;

/** A safe diagnostic for saved evidence that exceeds comparison limits. */
class TransactionEvidenceLimitException extends RuntimeException
{
}

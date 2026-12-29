<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync;

interface ProviderInterface
{
    /**
     * Return one complete provider day or fail without exposing credentials or payloads.
     *
     * @param array $config
     * @param string $day
     */
    public function fetch(array $config, string $day): array;
}

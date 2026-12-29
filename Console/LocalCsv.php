<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Console;

use InvalidArgumentException;
use Magento\Framework\Filesystem\Driver\File;

class LocalCsv
{
    /**
     * Initialize the local file reader for CLI imports and reconciliation.
     *
     * @param File $files
     */
    public function __construct(private readonly File $files)
    {
    }

    /**
     * Read a regular local file without following stream wrappers.
     *
     * @param mixed $path
     * @param int $limit
     */
    public function read(mixed $path, int $limit): string
    {
        if (!is_string($path) || $path === '' || str_contains($path, "\0")
            || preg_match('~\A(?:[A-Za-z][A-Za-z0-9+.-]*:|[/\\\\]{2})~', $path)
            || !$this->files->isFile($path) || !$this->files->isReadable($path)) {
            throw new InvalidArgumentException((string)__('Provide --file as a readable local CSV file.'));
        }
        $stream = $this->files->fileOpen($path, 'rb');
        $csv = '';
        try {
            while (strlen($csv) <= $limit) {
                $chunk = $this->files->fileRead($stream, min(8192, $limit + 1 - strlen($csv)));
                if ($chunk === '') {
                    break;
                }
                $csv .= $chunk;
            }
        } finally {
            $this->files->fileClose($stream);
        }
        if (strlen($csv) > $limit) {
            throw new InvalidArgumentException((string)__('The CSV exceeds the size limit.'));
        }
        return $csv;
    }
}

<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Cost;

use InvalidArgumentException;

class Input
{
    public const COLUMNS = [
        'type', 'document', 'order', 'shipment', 'transaction', 'category', 'amount', 'currency',
        'source', 'reference', 'revision', 'allocation', 'line', 'date', 'action',
    ];

    public const FIELDS = [...self::COLUMNS, 'note'];
    public const MAX_BYTES = 524288;
    public const MAX_RECORDS = 500;

    /**
     * Parse a bounded CSV file with an exact header.
     *
     * @param string $csv
     * @return array
     */
    public function parse(string $csv): array
    {
        if (strlen($csv) > self::MAX_BYTES) {
            $this->fail(1, (string)__('The CSV exceeds the size limit.'));
        }
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }
        $records = $this->records($csv);
        $columns = $records[0] ?? [];
        if ($columns !== self::COLUMNS && $columns !== self::FIELDS) {
            $this->fail(1, (string)__('The CSV header must match the required columns in order.'));
        }
        array_shift($records);
        if (count($records) === 0) {
            $this->fail(2, (string)__('Provide at least one cost record.'));
        }
        $rows = [];
        foreach ($records as $index => $record) {
            $number = $index + 2;
            if (count($record) !== count($columns)) {
                $this->fail($number, (string)__('The CSV record has an incorrect number of columns.'));
            }
            $rows[] = $this->normalize(array_combine($columns, $record), $number);
        }
        return $rows;
    }

    /**
     * Validate and normalize a manual or CSV record.
     *
     * @param array $row
     * @param int $number
     * @return array
     */
    public function normalize(array $row, int $number = 1): array
    {
        if (array_diff(array_keys($row), self::FIELDS)) {
            $this->fail($number, (string)__('The record contains an unknown column.'));
        }
        $values = [];
        foreach (self::FIELDS as $column) {
            $value = array_key_exists($column, $row) ? $row[$column] : '';
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/\p{Cc}/u', $value)) {
                $this->fail($number, (string)__('Each value must be UTF-8 text without control characters.'));
            }
            $values[$column] = trim($value, ' ');
        }
        if (!in_array($values['type'], ['invoice', 'creditmemo'], true)) {
            $this->fail($number, (string)__('Choose invoice or creditmemo for the document type.'));
        }
        if ($values['document'] === '' && $values['order'] === ''
            && $values['shipment'] === '' && $values['transaction'] === '') {
            $this->fail($number, (string)__('Provide at least one document, order, shipment or transaction selector.'));
        }
        foreach (['document' => 50, 'order' => 50, 'shipment' => 50, 'transaction' => 255] as $field => $length) {
            if (mb_strlen($values[$field], 'UTF-8') > $length) {
                $this->fail($number, (string)__('A document, order, shipment or transaction ID is too long.'));
            }
        }
        if (!in_array($values['category'], [...Distribution::EXPENSES, 'recovery', 'unit_cost'], true)) {
            $this->fail($number, (string)__('Choose a supported cost category.'));
        }
        if (!preg_match('/\A[+-]?[0-9]{1,12}(?:\.[0-9]{1,4})?\z/', $values['amount'])) {
            $this->fail($number, (string)__('Enter a decimal amount with up to 12 integer and 4 fractional digits.'));
        }
        $values['amount'] = bcadd($values['amount'], '0', 4);
        if ($values['category'] === 'recovery'
            && ($values['type'] !== 'creditmemo' || bccomp($values['amount'], '0', 4) < 0)) {
            $this->fail($number, (string)__('Recovery requires a credit memo and a nonnegative quantity.'));
        }
        if (!preg_match('/\A[A-Z]{3}\z/', $values['currency'])) {
            $this->fail($number, (string)__('Enter a three-letter uppercase currency code.'));
        }
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,39}\z/', $values['source'])) {
            $this->fail($number, (string)__('Enter a valid source identifier of up to 40 characters.'));
        }
        if ($values['reference'] === '' || mb_strlen($values['reference'], 'UTF-8') > 96) {
            $this->fail($number, (string)__('Enter a reference of up to 96 characters.'));
        }
        $values['revision'] = $values['revision'] === '' ? '1' : $values['revision'];
        if (!preg_match('/\A[1-9][0-9]{0,8}\z/', $values['revision'])) {
            $this->fail($number, (string)__('Enter a positive revision of up to 9 digits.'));
        }
        $values['allocation'] = $values['allocation'] === '' ? 'sales' : $values['allocation'];
        if ($values['category'] === 'unit_cost') {
            $free = $values['amount'] === '0.0000' && $values['action'] !== 'void';
            if ($values['line'] === '' || $values['note'] === '' || bccomp($values['amount'], '0', 4) < 0) {
                $this->fail($number, (string)__('Enter a financial line, a nonnegative unit cost and its reason.'));
            }
            if ($values['allocation'] !== ($free ? 'free' : 'sales')) {
                $this->fail($number, (string)__('Choose free to confirm zero unit cost. Otherwise use sales.'));
            }
        } elseif (!in_array($values['allocation'], ['sales', 'qty', 'weight'], true)) {
            $this->fail($number, (string)__('Choose sales, qty or weight for allocation.'));
        }
        if ($values['line'] !== '' && (!preg_match('/\A[1-9][0-9]{0,9}\z/', $values['line'])
            || bccomp($values['line'], '4294967295', 0) > 0)) {
            $this->fail($number, (string)__('Enter a positive document row ID within the unsigned 32-bit range.'));
        }
        if ($values['category'] === 'recovery' && $values['line'] === '') {
            $this->fail($number, (string)__('Recovery requires a document row ID.'));
        }
        if (!preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $values['date'], $date)
            || (int)$date[1] < 1000 || !checkdate((int)$date[2], (int)$date[3], (int)$date[1])) {
            $this->fail($number, (string)__('Enter a valid calendar date in YYYY-MM-DD format.'));
        }
        $values['action'] = $values['action'] === '' ? 'post' : $values['action'];
        if (!in_array($values['action'], ['post', 'void'], true)
            || ($values['action'] === 'void' && bccomp($values['amount'], '0', 4) !== 0)) {
            $this->fail($number, (string)__('Choose post or void, and use zero amount for void.'));
        }
        if (mb_strlen($values['note'], 'UTF-8') > 255) {
            $this->fail($number, (string)__('Enter a note of up to 255 characters.'));
        }
        $values['row'] = $number;
        return $values;
    }

    /**
     * Read RFC-style quoted fields and reject malformed quoting.
     *
     * @param string $csv
     * @return array
     */
    private function records(string $csv): array
    {
        $records = [];
        $fields = [];
        $field = '';
        $state = 'start';
        $length = strlen($csv);
        for ($i = 0; $i < $length; $i++) {
            $char = $csv[$i];
            if ($state === 'quoted') {
                if ($char === '"') {
                    if ($i + 1 < $length && $csv[$i + 1] === '"') {
                        $field .= '"';
                        $i++;
                    } else {
                        $state = 'closed';
                    }
                } else {
                    $field .= $char;
                }
                continue;
            }
            if ($char === ',' || $char === "\n" || $char === "\r") {
                if ($char === "\r") {
                    if ($i + 1 >= $length || $csv[$i + 1] !== "\n") {
                        $this->fail(count($records) + 1, (string)__('Use LF or CRLF record separators.'));
                    }
                    $i++;
                }
                $fields[] = $field;
                if (count($fields) > count(self::FIELDS)
                    || ($char === ',' && count($fields) === count(self::FIELDS))) {
                    $this->fail(count($records) + 1, (string)__('The CSV record has an incorrect number of columns.'));
                }
                $field = '';
                $state = 'start';
                if ($char !== ',') {
                    $records[] = $fields;
                    $fields = [];
                    if (count($records) > self::MAX_RECORDS + 1) {
                        $this->fail(count($records), (string)__('The CSV exceeds the record limit.'));
                    }
                }
                continue;
            }
            if ($char === '"' && $state === 'start') {
                $state = 'quoted';
            } elseif ($state === 'closed' || $char === '"') {
                $this->fail(count($records) + 1, (string)__('The CSV contains malformed quoting.'));
            } else {
                $field .= $char;
                $state = 'plain';
            }
        }
        if ($state === 'quoted') {
            $this->fail(count($records) + 1, (string)__('The CSV contains an unterminated quoted field.'));
        }
        if ($fields || $state !== 'start') {
            $fields[] = $field;
            $records[] = $fields;
            if (count($records) > self::MAX_RECORDS + 1) {
                $this->fail(count($records), (string)__('The CSV exceeds the record limit.'));
            }
        }
        return $records;
    }

    /**
     * Raise a localized error without exposing input values.
     *
     * @param int $number
     * @param string $message
     * @return never
     */
    private function fail(int $number, string $message): never
    {
        throw new InvalidArgumentException((string)__('Row %1: %2', $number, $message));
    }
}

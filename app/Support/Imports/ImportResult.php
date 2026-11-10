<?php

declare(strict_types=1);

namespace App\Support\Imports;

final readonly class ImportResult
{
    /**
     * @param  list<FailedRow>  $failedRows
     * @param  list<string>  $columns  Template headers of the mapped fields, in template order.
     */
    public function __construct(
        public int $created,
        public int $updated,
        public array $failedRows,
        public array $columns,
    ) {}

    public function failed(): int
    {
        return count($this->failedRows);
    }
}

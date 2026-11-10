<?php

declare(strict_types=1);

namespace App\Support\Imports;

final readonly class FailedRow
{
    /**
     * @param  list<string>  $errors
     * @param  array<string, string>  $values  Original cell values keyed by template header.
     */
    public function __construct(
        public int $rowNumber,
        public array $errors,
        public array $values,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Actions\Products;

use App\Exceptions\InvalidImportFileException;
use Generator;
use Spatie\SimpleExcel\SimpleExcelReader;
use Throwable;

/**
 * Positional, lazy access to the first sheet of an uploaded xlsx or csv file.
 */
final class ReadImportSheet
{
    /** @var list<string> */
    public const array EXTENSIONS = ['xlsx', 'csv'];

    /**
     * The header row as strings (BOM stripped).
     *
     * @return list<string>
     *
     * @throws InvalidImportFileException
     */
    public function header(string $path, string $extension): array
    {
        foreach ($this->rows($path, $extension) as $cells) {
            $header = array_map(fn (mixed $cell): string => self::cellToString($cell), $cells);

            if (array_filter($header, fn (string $value): bool => mb_trim($value) !== '') === []) {
                throw new InvalidImportFileException('The file has no header row.');
            }

            return $header;
        }

        throw new InvalidImportFileException('The file has no header row.');
    }

    /**
     * Data rows keyed by their 1-based row number in the file (the header is row 1), empty rows included.
     *
     * @return Generator<int, list<mixed>>
     *
     * @throws InvalidImportFileException
     */
    public function dataRows(string $path, string $extension): Generator
    {
        $number = 0;

        foreach ($this->rows($path, $extension) as $cells) {
            $number++;

            if ($number === 1) {
                continue;
            }

            yield $number => $cells;
        }
    }

    /**
     * Count non-empty data rows, stopping once the limit is exceeded.
     *
     * @throws InvalidImportFileException
     */
    public function countDataRows(string $path, string $extension, int $limit): int
    {
        $count = 0;

        foreach ($this->dataRows($path, $extension) as $cells) {
            if (! self::isEmptyRow($cells)) {
                $count++;
            }

            if ($count > $limit) {
                break;
            }
        }

        return $count;
    }

    /**
     * @param  list<mixed>  $cells
     */
    public static function isEmptyRow(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (self::cellToString($cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Render a cell value as the text the user would see.
     */
    public static function cellToString(mixed $cell): string
    {
        return match (true) {
            $cell === null => '',
            is_bool($cell) => $cell ? 'TRUE' : 'FALSE',
            $cell instanceof \DateTimeInterface => $cell->format('Y-m-d H:i:s'),
            is_float($cell) => self::floatToString($cell),
            is_scalar($cell) => mb_trim((string) $cell),
            default => '',
        };
    }

    private static function floatToString(float $value): string
    {
        $text = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');

        return $text === '' || $text === '-' ? '0' : $text;
    }

    /**
     * @return Generator<int, list<mixed>>
     *
     * @throws InvalidImportFileException
     */
    private function rows(string $path, string $extension): Generator
    {
        if (! in_array($extension, self::EXTENSIONS, true)) {
            throw new InvalidImportFileException('Only .xlsx and .csv files can be imported.');
        }

        try {
            $reader = SimpleExcelReader::create($path, $extension)->noHeaderRow()->preserveEmptyRows();
            $first = true;

            foreach ($reader->getRows() as $row) {
                $cells = array_values($row);

                if ($first && isset($cells[0]) && is_string($cells[0])) {
                    $cells[0] = preg_replace('/^\xEF\xBB\xBF/', '', $cells[0]);
                }

                $first = false;

                yield $cells;
            }
        } catch (Throwable $exception) {
            throw new InvalidImportFileException('The file could not be read. Check that it is a valid .xlsx or comma-separated .csv file.', previous: $exception);
        }
    }
}

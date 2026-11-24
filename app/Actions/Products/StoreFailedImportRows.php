<?php

declare(strict_types=1);

namespace App\Actions\Products;

use App\Support\Imports\ImportResult;
use http\Exception\RuntimeException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Writes the failed rows of an import to a private CSV that expires after 30 minutes.
 */
final class StoreFailedImportRows
{
    public const string DISK = 'local';

    public const string DIRECTORY = 'import-failures';

    public const int LIFETIME_MINUTES = 30;

    /**
     * Store the failed rows and return the file's UUID.
     *
     * Only the mapped columns are written, so re-importing the corrected file cannot clear unmapped fields.
     */
    public function handle(ImportResult $result): string
    {
        $this->deleteExpiredFiles();

        $uuid = (string) Str::uuid();
        $stream = fopen('php://temp', 'r+b');
        if (! $stream) {
            throw new RuntimeException('Unable to open temp file');
        }

        fputcsv($stream, ['row', 'errors', ...$result->columns], escape: '');

        foreach ($result->failedRows as $failedRow) {
            $values = array_map(
                fn (string $header): string => $failedRow->values[$header] ?? '',
                $result->columns,
            );

            fputcsv($stream, array_map(
                self::neutraliseFormula(...),
                [(string) $failedRow->rowNumber, implode(' ', $failedRow->errors), ...$values],
            ), escape: '');
        }

        rewind($stream);
        Storage::disk(self::DISK)->put(self::pathFor($uuid), (string) stream_get_contents($stream));
        fclose($stream);

        return $uuid;
    }

    public static function pathFor(string $uuid): string
    {
        return self::DIRECTORY.'/'.$uuid.'.csv';
    }

    /**
     * Prefix cells a spreadsheet would run as a formula, so opening the file cannot execute them.
     */
    public static function neutraliseFormula(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    private function deleteExpiredFiles(): void
    {
        $disk = Storage::disk(self::DISK);
        $cutoff = now()->subMinutes(self::LIFETIME_MINUTES)->getTimestamp();

        foreach ($disk->files(self::DIRECTORY) as $file) {
            if ($disk->lastModified($file) < $cutoff) {
                $disk->delete($file);
            }
        }
    }
}

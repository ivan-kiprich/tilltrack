<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Actions;

use App\Actions\Products\ImportProducts;
use App\Actions\Products\ReadImportSheet;
use App\Actions\Products\StoreFailedImportRows;
use App\Enums\ProductImportField;
use App\Exceptions\InvalidImportFileException;
use App\Models\Product;
use App\Models\User;
use App\Support\Imports\ImportResult;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Header action on the product list: upload an .xlsx/.csv file, map its columns, import.
 */
final class ImportProductsAction extends Action
{
    /** @var list<string> */
    private const array MIME_TYPES = [
        'text/csv', 'text/x-csv', 'application/csv', 'application/x-csv', 'text/comma-separated-values',
        'text/x-comma-separated-values', 'text/plain', 'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip',
    ];

    public static function getDefaultName(): string
    {
        return 'importProducts';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Import')
            ->icon('heroicon-o-arrow-up-tray')
            ->color('gray')
            ->authorize('import', Product::class)
            ->modalHeading('Import products')
            ->modalDescription('Rows are matched by SKU, else by name. The quantity in the file replaces the current stock, so sales made since the file was exported are overwritten. Imported products can only be archived, never permanently deleted.')
            ->modalSubmitActionLabel('Import')
            ->schema([
                FileUpload::make('file')
                    ->label('File (.xlsx or .csv, max 2 MB)')
                    ->acceptedFileTypes(self::MIME_TYPES)
                    ->maxSize(2048)
                    ->storeFiles(false)
                    ->visibility('private')
                    ->required()
                    ->rules(['extensions:csv,xlsx', fn (): Closure => self::readableFileRule()])
                    ->afterStateUpdated(function (FileUpload $component, Component $livewire, Set $set, mixed $state): void {
                        $set('mapping', null);

                        if (! $state instanceof TemporaryUploadedFile) {
                            return;
                        }

                        try {
                            $livewire->validateOnly($component->getStatePath());
                        } catch (ValidationException $exception) {
                            $component->state([]);

                            throw $exception;
                        }

                        $set('mapping', self::guessMapping(self::header($state) ?? []));
                    }),
                Fieldset::make('Columns')
                    ->statePath('mapping')
                    ->columns(1)
                    ->inlineLabel()
                    ->visible(fn (Get $get): bool => $get('file') instanceof TemporaryUploadedFile)
                    ->schema(fn (Get $get): array => self::mappingSelects(self::header($get('file')) ?? [])),
            ])
            ->action(function (array $data, Component $livewire): void {
                /** @var User $actor */
                $actor = Auth::user();
                /** @var TemporaryUploadedFile $file */
                $file = $data['file'];

                $mapping = array_map(
                    intval(...),
                    array_filter($data['mapping'] ?? [], fn (mixed $index): bool => is_numeric($index)),
                );

                try {
                    $result = app(ImportProducts::class)->handle($actor, $file->getRealPath(), self::extension($file), $mapping);
                } catch (InvalidImportFileException $exception) {
                    Notification::make()->title('Import failed')->body($exception->getMessage())->danger()->send();

                    return;
                } finally {
                    $file->delete();
                }

                $livewire->dispatch('refresh-sidebar');

                self::notify($result);
            });
    }

    /**
     * @param  list<string>  $header
     * @return array<string, int|null>
     */
    public static function guessMapping(array $header): array
    {
        $mapping = [];

        foreach (ProductImportField::cases() as $field) {
            $mapping[$field->value] = null;

            foreach ($header as $index => $title) {
                if (ProductImportField::guessFor($title) === $field && ! in_array($index, $mapping, true)) {
                    $mapping[$field->value] = $index;

                    break;
                }
            }
        }

        return $mapping;
    }

    /**
     * @param  list<string>  $header
     * @return list<Select>
     */
    private static function mappingSelects(array $header): array
    {
        $options = [];
        $counts = array_count_values(array_map(mb_strtolower(...), $header));

        foreach ($header as $index => $title) {
            $position = $index + 1;

            $options[$index] = match (true) {
                $title === '' => "Column {$position}",
                $counts[mb_strtolower($title)] > 1 => "{$title} (column {$position})",
                default => $title,
            };
        }

        return array_map(
            fn (ProductImportField $field): Select => Select::make($field->value)
                ->label($field->label())
                ->options($options)
                ->placeholder($field->isRequired() ? 'Choose a column' : 'Not imported')
                ->required($field->isRequired())
                ->rules([
                    fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($field, $get): void {
                        foreach (ProductImportField::cases() as $other) {
                            if ($other !== $field && is_numeric($value) && (string) $get($other->value) === (string) $value) {
                                $fail('This column is already mapped to '.$other->label().'.');

                                return;
                            }
                        }
                    },
                ]),
            ProductImportField::cases(),
        );
    }

    private static function readableFileRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! $value instanceof TemporaryUploadedFile || ! in_array(self::extension($value), ReadImportSheet::EXTENSIONS, true)) {
                return;
            }

            try {
                $sheet = app(ReadImportSheet::class);
                $sheet->header($value->getRealPath(), self::extension($value));

                if ($sheet->countDataRows($value->getRealPath(), self::extension($value), ImportProducts::MAX_ROWS) > ImportProducts::MAX_ROWS) {
                    $fail('The file has more than '.number_format(ImportProducts::MAX_ROWS).' rows. Split it into smaller files.');
                }
            } catch (InvalidImportFileException $exception) {
                $fail($exception->getMessage());
            }
        };
    }

    /**
     * @return list<string>|null
     */
    private static function header(mixed $file): ?array
    {
        if (! $file instanceof TemporaryUploadedFile || ! in_array(self::extension($file), ReadImportSheet::EXTENSIONS, true)) {
            return null;
        }

        try {
            return app(ReadImportSheet::class)->header($file->getRealPath(), self::extension($file));
        } catch (InvalidImportFileException) {
            return null;
        }
    }

    private static function extension(TemporaryUploadedFile $file): string
    {
        return mb_strtolower($file->getClientOriginalExtension());
    }

    private static function notify(ImportResult $result): void
    {
        $notification = Notification::make()
            ->title('Import finished')
            ->body("Created: {$result->created}. Updated: {$result->updated}. Failed: {$result->failed()}.");

        if ($result->failed() === 0) {
            $notification->success()->send();

            return;
        }

        $url = URL::temporarySignedRoute(
            'admin.products.import-failures',
            now()->addMinutes(StoreFailedImportRows::LIFETIME_MINUTES),
            ['file' => app(StoreFailedImportRows::class)->handle($result)],
        );

        $notification->warning()
            ->persistent()
            ->actions([
                Action::make('downloadFailedRows')
                    ->label('Download failed rows')
                    ->url($url),
            ])
            ->send();
    }
}

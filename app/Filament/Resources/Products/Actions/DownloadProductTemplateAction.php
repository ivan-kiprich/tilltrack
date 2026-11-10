<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Actions;

use App\Enums\ProductImportField;
use App\Models\Product;
use Filament\Actions\Action;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Header action on the product list: download an empty CSV with the import headers.
 */
final class DownloadProductTemplateAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'downloadProductTemplate';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Download template')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->authorize('import', Product::class)
            ->action(fn (): StreamedResponse => response()->streamDownload(
                function (): void {
                    echo implode(',', ProductImportField::templateHeaders())."\n";
                },
                'product-import-template.csv',
                ['Content-Type' => 'text/csv; charset=UTF-8'],
            ));
    }
}

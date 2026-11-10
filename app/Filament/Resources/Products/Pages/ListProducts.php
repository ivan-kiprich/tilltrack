<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\Actions\DownloadProductTemplateAction;
use App\Filament\Resources\Products\Actions\ImportProductsAction;
use App\Filament\Resources\Products\ProductResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ImportProductsAction::make(),
            DownloadProductTemplateAction::make(),
            CreateAction::make(),
        ];
    }
}

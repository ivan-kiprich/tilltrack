<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('shop.shop_name', (string) config('app.name'));
        $this->migrator->add('shop.currency', 'USD');
        $this->migrator->add('shop.timezone', (string) config('app.timezone'));
        $this->migrator->add('shop.low_stock_threshold', 5);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('shop.shop_name');
        $this->migrator->deleteIfExists('shop.currency');
        $this->migrator->deleteIfExists('shop.timezone');
        $this->migrator->deleteIfExists('shop.low_stock_threshold');
    }
};

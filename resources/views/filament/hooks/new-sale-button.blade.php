<div class="flex items-center" data-testid="topbar-new-sale">
    <x-filament::button
        tag="a"
        :href="route('sales.create')"
        icon="heroicon-m-plus"
        size="sm"
    >
        <span class="hidden sm:inline">New Sale</span>
        <span class="sr-only sm:hidden">New Sale</span>
    </x-filament::button>
</div>

<?php

declare(strict_types=1);

namespace App\Actions\Settings;

use App\Models\User;

final class RecordShopSettingsChange
{
    /**
     * Write an activity log entry with the changed shop settings. Does nothing when nothing changed.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public function handle(?User $actor, array $old, array $new): void
    {
        $oldChanges = [];
        $newChanges = [];

        foreach ($new as $key => $value) {
            if (! array_key_exists($key, $old) || $old[$key] !== $value) {
                $oldChanges[$key] = $old[$key] ?? null;
                $newChanges[$key] = $value;
            }
        }

        if ($newChanges === []) {
            return;
        }

        activity('settings')
            ->causedBy($actor)
            ->withProperties(['old' => $oldChanges, 'attributes' => $newChanges])
            ->event('updated')
            ->log('Shop settings updated');
    }
}

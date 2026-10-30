<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

use Illuminate\Console\Command;
use Illuminate\Database\Seeder;
use ReflectionProperty;

/**
 * Console output helpers for seeders that may run without a console command (for example in tests).
 *
 * The base Seeder declares `$command` as non-nullable although it is null until a command attaches.
 */
trait ReportsToConsole
{
    protected function info(string $message): void
    {
        $this->console()?->info($message);
    }

    protected function warn(string $message): void
    {
        $this->console()?->warn($message);
    }

    protected function error(string $message): void
    {
        $this->console()?->error($message);
    }

    private function console(): ?Command
    {
        $command = (new ReflectionProperty(Seeder::class, 'command'))->getValue($this);

        return $command instanceof Command ? $command : null;
    }
}

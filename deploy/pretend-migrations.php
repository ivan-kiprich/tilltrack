<?php

/**
 * Print the SQL that the given migration files would run, without executing it.
 *
 * Usage: php pretend-migrations.php <app-base-path> <env-file-name> <migration-file>...
 *
 * The env file (relative to the app base path) must point to a database of the
 * same driver/version as production. Queries are only "pretended", nothing is
 * written. Each migration is followed by the INSERT that registers it in the
 * migrations table, so `php artisan migrate` will consider it already run.
 */

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

[$script, $basePath, $envFile] = array_pad(array_slice($argv, 0, 3), 3, null);
$migrationFiles = array_slice($argv, 3);

if ($basePath === null || $envFile === null || $migrationFiles === []) {
    fwrite(STDERR, "Usage: php {$script} <app-base-path> <env-file-name> <migration-file>...\n");
    exit(1);
}

require $basePath.'/vendor/autoload.php';

$app = require $basePath.'/bootstrap/app.php';
$app->loadEnvironmentFrom($envFile);
$app->make(Kernel::class)->bootstrap();

$migrationsConfig = config('database.migrations');
$migrationsTable = is_array($migrationsConfig) ? ($migrationsConfig['table'] ?? 'migrations') : (string) $migrationsConfig;

echo '-- Generated '.date('Y-m-d H:i:s')." by deploy/pretend-migrations.php\n";
echo "-- REVIEW BEFORE RUNNING. Data migrations that SELECT rows return nothing in pretend mode.\n\n";
echo "SET @deploy_batch = (SELECT COALESCE(MAX(`batch`), 0) + 1 FROM `{$migrationsTable}`);\n\n";

foreach ($migrationFiles as $migrationFile) {
    $migrationName = basename($migrationFile, '.php');
    $migration = require $migrationFile;

    if (! is_object($migration) || ! method_exists($migration, 'up')) {
        fwrite(STDERR, "Skipping {$migrationName}: file does not return a migration instance.\n");
        echo "-- SKIPPED {$migrationName}: not an anonymous migration class, write SQL by hand.\n\n";

        continue;
    }

    /** @var Connection $connection */
    $connection = DB::connection(method_exists($migration, 'getConnection') ? $migration->getConnection() : null);

    $queries = $connection->pretend(function () use ($migration): void {
        $migration->up();
    });

    echo "-- ---------------------------------------------------------------\n";
    echo "-- {$migrationName}\n";
    echo "-- ---------------------------------------------------------------\n";

    if ($queries === []) {
        echo "-- (no queries captured: check the migration manually)\n";
    }

    foreach ($queries as $query) {
        $sql = $connection->getQueryGrammar()->substituteBindingsIntoRawSql(
            $query['query'],
            $connection->prepareBindings($query['bindings']),
        );

        echo rtrim($sql, "; \n").";\n";
    }

    $quotedName = $connection->getPdo()->quote($migrationName);
    echo "INSERT INTO `{$migrationsTable}` (`migration`, `batch`) VALUES ({$quotedName}, @deploy_batch);\n\n";
}

<?php

namespace Tests;

use App\Models\Book;
use App\Models\Genre;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;

/**
 * Destructive DB tests: opt in with BOOKSHELF_DB_TESTS=1 only after review.
 * RefreshDatabase runs migrate:fresh against testing once per process (no seed),
 * then rolls back each test's transaction. Never use parallel execution here.
 */
abstract class DatabaseTestCase extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql'];

    protected function beforeRefreshingDatabase(): void
    {
        // This hook runs BEFORE RefreshDatabase can initialize any tables.
        if (getenv('BOOKSHELF_DB_TESTS') !== '1') {
            throw new RuntimeException('DB tests are disabled. Review the testing DB before setting BOOKSHELF_DB_TESTS=1.');
        }

        if (! $this->app->environment('testing') || $this->app->configurationIsCached()) {
            throw new RuntimeException('DB tests require APP_ENV=testing and no cached configuration.');
        }

        $config = config('database.connections.mysql');
        if (config('database.default') !== 'mysql'
            || ! is_array($config)
            || ($config['driver'] ?? null) !== 'mysql'
            || ($config['database'] ?? null) !== 'testing'
            || ! empty($config['url'])
            || ! empty($config['read'])
            || ! empty($config['write'])
            || ! empty($config['prefix'])) {
            throw new RuntimeException('Refusing DB tests: require a single MySQL testing connection without URL, replicas or prefix.');
        }

        $connection = $this->app->make('db')->connection('mysql');
        if ($connection->getDatabaseName() !== 'testing'
            || $connection->getConfig('database') !== 'testing'
            || $connection->getDriverName() !== 'mysql') {
            throw new RuntimeException('Resolved DB connection is not MySQL testing.');
        }

        foreach ([new User, new Book, new Genre, new Review] as $model) {
            if ($model->getConnection() !== $connection) {
                throw new RuntimeException('All tested models must use the guarded MySQL connection.');
            }
        }

        // Read the actual WRITE connection; do not trust DB_DATABASE alone.
        $actual = $connection->getPdo()->query('SELECT DATABASE() AS db, VERSION() AS version')->fetch(\PDO::FETCH_ASSOC);
        if ($actual['db'] !== 'testing' || ! str_starts_with($actual['version'], '8.4.')) {
            throw new RuntimeException('Actual connection must be testing on MySQL 8.4. No initialization was started.');
        }
    }
}

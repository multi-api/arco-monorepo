<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Database;

use Illuminate\Contracts\Container\Container;
use Multiapi\Arco\Laravel\Env;

/**
 * releaseDatabaseConnections() (ARCO_RELEASE_DB_CONNECTIONS=1): a warm function closes its database connections after
 * every request and every queue invocation instead of keeping them for the next one. An open connection keeps a
 * database that pauses when idle (Aurora Serverless v2 with a minimum of 0 ACU) awake as long as the function stays
 * warm. Laravel reopens a closed connection on the next query, at the cost of one connect per request.
 */
final class DatabaseConnections
{
    public const RELEASE_ENV = 'ARCO_RELEASE_DB_CONNECTIONS';
    /** Octane's event after each request of the web function's FrankenPHP worker. */
    public const OCTANE_REQUEST_TERMINATED = 'Laravel\\Octane\\Events\\RequestTerminated';

    public static function releaseEnabled(): bool
    {
        return Env::get(self::RELEASE_ENV) === '1';
    }

    /** Closes every connection the app opened so far; one the app never resolved stays untouched. */
    public static function release(Container $app): void
    {
        if (! $app->resolved('db')) {
            return;
        }
        $manager = $app->make('db');
        $connections = is_object($manager) && method_exists($manager, 'getConnections') ? $manager->getConnections() : [];
        foreach (is_iterable($connections) ? $connections : [] as $connection) {
            if (is_object($connection) && method_exists($connection, 'disconnect')) {
                $connection->disconnect();
            }
        }
    }
}

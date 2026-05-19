# Laravel + MySQL Primary/Replica Replication with Automatic Read Fallback

A production-style implementation of MySQL Primary/Replica replication for Laravel (Sail/Docker), with automatic read fallback when the replica fails and a read-only mode when the primary fails.

## Features

- MySQL Primary/Replica replication via Docker
- Laravel read/write splitting
- Sticky reads (fresh data after writes in the same request)
- Automatic fallback to primary when replica is unreachable
- Read-only mode when primary is down
- Split-brain prevention (writes never go to replica)
- Single-log-per-request fallback warning

## Architecture

```
                    +----------------------+
                    |     Laravel App      |
                    +----------+-----------+
                               |
                  +------------+------------+
                  |                         |
               WRITE                      READ
                  |                         |
                  v                         v
        +-------------------+     +-------------------+
        | MySQL Primary DB  | --> | MySQL Replica DB  |
        | (Write Source)    |     | (Read Only)       |
        +-------------------+     +-------------------+
                  |
            Binary Log
```

### Behavior Matrix

| Scenario                 | Reads             | Writes  |
| ------------------------ | ----------------- | ------- |
| Primary up, Replica up   | Replica           | Primary |
| Replica down             | Primary (fallback) | Primary |
| Primary down             | Replica           | Blocked |
| Both down                | Fail              | Fail    |

## Requirements

- Docker / Docker Compose
- Laravel 11 with Sail
- PHP 8.2+
- MySQL 8.0

## Setup

### 1. Docker Compose

Add the primary and replica services to `docker-compose.yml`:

```yaml
services:
    mysql-primary:
        image: mysql/mysql-server:8.0
        ports:
            - '3306:3306'
        environment:
            MYSQL_ROOT_PASSWORD: password
            MYSQL_DATABASE: laravel
            MYSQL_USER: sail
            MYSQL_PASSWORD: password
        command: >
            --server-id=1
            --log-bin=mysql-bin
            --binlog-format=ROW
        volumes:
            - sail-mysql-primary:/var/lib/mysql
        networks:
            - sail

    mysql-replica:
        image: mysql/mysql-server:8.0
        ports:
            - '3307:3306'
        environment:
            MYSQL_ROOT_PASSWORD: password
            MYSQL_DATABASE: laravel
            MYSQL_USER: sail
            MYSQL_PASSWORD: password
        command: >
            --server-id=2
            --relay-log=mysql-relay-bin
            --read-only=ON
        volumes:
            - sail-mysql-replica:/var/lib/mysql
        networks:
            - sail
        depends_on:
            - mysql-primary

volumes:
    sail-mysql-primary:
    sail-mysql-replica:
```

Start the stack:

```bash
./vendor/bin/sail up -d
```

### 2. Configure Replication

**On the primary**, create a replication user:

```bash
docker exec -it mysql-primary mysql -uroot -p
```

```sql
CREATE USER 'replica_user'@'%' IDENTIFIED BY 'replica_pass';
GRANT REPLICATION SLAVE ON *.* TO 'replica_user'@'%';
FLUSH PRIVILEGES;

SHOW MASTER STATUS;
```

Note the `File` and `Position` values.

**On the replica**, point it at the primary:

```bash
docker exec -it mysql-replica mysql -uroot -p
```

```sql
STOP REPLICA;

CHANGE REPLICATION SOURCE TO
  SOURCE_HOST='mysql-primary',
  SOURCE_USER='replica_user',
  SOURCE_PASSWORD='replica_pass',
  SOURCE_LOG_FILE='mysql-bin.000003',
  SOURCE_LOG_POS=893,
  GET_SOURCE_PUBLIC_KEY=1;

START REPLICA;

SHOW REPLICA STATUS\G
```

Verify these values:

```
Replica_IO_Running: Yes
Replica_SQL_Running: Yes
Seconds_Behind_Source: 0
```

### 3. Laravel Configuration

**`.env`**

```env
DB_CONNECTION=mysql
DB_HOST=mysql-primary
DB_WRITE_HOST=mysql-primary
DB_READ_HOST=mysql-replica
DB_PORT=3306
DB_DATABASE=laravel
DB_USERNAME=sail
DB_PASSWORD=password
```

**`config/database.php`**

```php
'mysql' => [
    'driver' => 'mysql',

    'read' => [
        'host' => [env('DB_READ_HOST')],
    ],

    'write' => [
        'host' => [env('DB_WRITE_HOST')],
    ],

    'sticky' => true,

    'host' => env('DB_HOST'),
    'port' => env('DB_PORT'),
    'database' => env('DB_DATABASE'),
    'username' => env('DB_USERNAME'),
    'password' => env('DB_PASSWORD'),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => true,
],
```

`sticky => true` keeps reads on the primary for the rest of the request after any write, so users see their own changes immediately even if the replica is lagging.

### 4. Run Migrations

```bash
./vendor/bin/sail artisan migrate
```

Migrations run against the primary and propagate to the replica through the binlog.

## Automatic Read Fallback

When the replica is unreachable, reads should transparently fall back to the primary. A custom connection class handles this.

**`app/Database/FallbackMySqlConnection.php`**

```php
<?php

namespace App\Database;

use Illuminate\Database\MySqlConnection;
use Throwable;

class FallbackMySqlConnection extends MySqlConnection
{
    protected bool $hasLoggedReplicaFailure = false;

    public function select($query, $bindings = [], $useReadPdo = true)
    {
        try {
            return parent::select($query, $bindings, $useReadPdo);
        } catch (Throwable $e) {
            if (! $useReadPdo || ! $this->isConnectionFailure($e)) {
                throw $e;
            }

            if (! $this->hasLoggedReplicaFailure) {
                logger()->warning('Replica failed, fallback to primary', [
                    'error' => $e->getMessage(),
                ]);
                $this->hasLoggedReplicaFailure = true;
            }

            return parent::select($query, $bindings, false);
        }
    }

    private function isConnectionFailure(Throwable $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'connection refused')
            || str_contains($message, 'server has gone away')
            || str_contains($message, 'no such host')
            || str_contains($message, 'connection timed out')
            || str_contains($message, 'could not connect')
            || str_contains($message, 'temporary failure in name resolution')
            || str_contains($message, 'php_network_getaddresses');
    }
}
```

Register it in `app/Providers/AppServiceProvider.php`:

```php
use App\Database\FallbackMySqlConnection;
use Illuminate\Database\Connection;

public function boot(): void
{
    Connection::resolverFor('mysql', function ($connection, $database, $prefix, $config) {
        return new FallbackMySqlConnection(
            $connection,
            $database,
            $prefix,
            $config
        );
    });
}
```

Only `SELECT` is overridden. Writes are never silently redirected to the replica — that's how you get split-brain.

## Read-Only Mode When Primary Fails

If the primary goes down, writes must be rejected rather than queued or misrouted.

**`app/Http/Middleware/BlockWritesIfPrimaryDown.php`**

```php
<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

class BlockWritesIfPrimaryDown
{
    public function handle($request, Closure $next)
    {
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'])) {
            return $next($request);
        }

        try {
            DB::connection('mysql')->getPdo();
        } catch (Throwable $e) {
            return response()->json([
                'message' => 'System is temporarily in read-only mode.',
            ], 503);
        }

        return $next($request);
    }
}
```

Register in `bootstrap/app.php`:

```php
->withMiddleware(function ($middleware) {
    $middleware->append(
        \App\Http\Middleware\BlockWritesIfPrimaryDown::class
    );
})
```

## Testing the Setup

### Verify Laravel reads from the replica

`server_id = 1` is the primary, `server_id = 2` is the replica.

### Replica down

```bash
docker stop mysql-replica
```

`GET /users` should still work. The log shows `Replica failed, fallback to primary` once.

### Primary down

```bash
docker stop mysql-primary
```

`POST /users` returns `503 Service Unavailable`. `GET /users` still serves from the replica.

### Both down

```bash
docker stop mysql-primary mysql-replica
```

App is unavailable, as expected.

## Why Writes Must Never Go to the Replica

Tempting shortcut: "primary is down, just write to the replica until it's back." This is split-brain:

```
Before failure:  Primary = A           Replica = A
During failure:  Primary = A (offline) Replica = A + B
After recovery:  Primary = A           Replica = A + B   ← diverged
```

There's no safe automatic merge. The application must reject writes when the primary is unavailable.

## Production Notes

This application-level fallback is excellent for learning and works for small deployments. In production, failover is usually handled at the infrastructure layer:

- **ProxySQL** — query routing, connection pooling, health checks
- **HAProxy** — TCP load balancing with health checks
- **MySQL Router** — official MySQL routing layer

```
Laravel → DB Proxy → Primary / Replica(s)
```

Benefits: centralized health checks, automatic routing, cleaner application code, and proper failover orchestration (including promoting a replica to primary).

## Key Concepts Covered

- MySQL binlog replication
- Laravel read/write splitting and `sticky` reads
- Graceful degradation
- Application-level fallback design
- Read-only mode for write outages
- Split-brain prevention

## License

MIT

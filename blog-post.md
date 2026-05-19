# Surviving Database Failures: Laravel + MySQL Replication with Automatic Read Fallback

Most Laravel tutorials stop at "set up read/write splitting in `config/database.php`." That's fine until the day your replica falls over at 3 AM and your entire app starts throwing `SQLSTATE[HY000] Connection refused`.

I wanted to build something that survives. Specifically:

- Reads go to the replica during normal operation
- If the replica dies, reads silently fall back to the primary
- If the primary dies, writes are blocked and the app enters read-only mode
- Writes **never** get redirected to the replica — even when the primary is down

This post walks through the whole thing: the architecture, the Laravel pieces, and the failure scenarios you actually need to think about.

## The Architecture

The setup is the classic primary/replica pair, running locally as two MySQL containers under Laravel Sail.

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

The primary writes every change to its binary log. The replica continuously tails that log and replays the same statements against its own copy. Laravel sends `INSERT`/`UPDATE`/`DELETE` to the primary and `SELECT` to the replica.

That's the happy path. The interesting stuff happens when something breaks.

## Setting Up Replication

The Docker side is straightforward — two MySQL services, the primary configured with binary logging, the replica configured with relay logs and read-only mode:

```yaml
mysql-primary:
    image: mysql/mysql-server:8.0
    command: >
        --server-id=1
        --log-bin=mysql-bin
        --binlog-format=ROW

mysql-replica:
    image: mysql/mysql-server:8.0
    command: >
        --server-id=2
        --relay-log=mysql-relay-bin
        --read-only=ON
```

After the containers are up, you create a replication user on the primary:

```sql
CREATE USER 'replica_user'@'%' IDENTIFIED BY 'replica_pass';
GRANT REPLICATION SLAVE ON *.* TO 'replica_user'@'%';
SHOW MASTER STATUS;
```

Then point the replica at the primary using the file and position from `SHOW MASTER STATUS`:

```sql
CHANGE REPLICATION SOURCE TO
  SOURCE_HOST='mysql-primary',
  SOURCE_USER='replica_user',
  SOURCE_PASSWORD='replica_pass',
  SOURCE_LOG_FILE='mysql-bin.000003',
  SOURCE_LOG_POS=893,
  GET_SOURCE_PUBLIC_KEY=1;

START REPLICA;
```

`SHOW REPLICA STATUS\G` should show both IO and SQL threads running with `Seconds_Behind_Source: 0`. That's replication working.

## Telling Laravel About It

Laravel has read/write splitting built in. You just declare separate hosts in `config/database.php`:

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
    // ...
],
```

The `sticky` flag is the small detail that prevents most "this user's data didn't update" bugs. Without it:

```
POST /users         → primary (write)
GET  /users (next)  → replica (lagging by 100ms) → user sees stale data
```

With `sticky => true`, once you write during a request, subsequent reads in that same request go to the primary. The user sees their own changes immediately.

Migrations are writes too, so `php artisan migrate` runs against the primary and the schema propagates to the replica through the binlog. Nothing special to configure.

## The First Failure: Replica Down

This is where the default setup falls apart. Stop the replica:

```bash
docker stop mysql-replica
```

…and every `GET` route throws `SQLSTATE[HY000] Connection refused`. The primary is fine. The data exists. The app is down because Laravel won't try the primary for reads.

The fix is a custom connection class that catches connection-level errors on `select()` and retries against the primary's PDO:

```php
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

Register it in `AppServiceProvider::boot()`:

```php
Connection::resolverFor('mysql', function ($connection, $database, $prefix, $config) {
    return new FallbackMySqlConnection($connection, $database, $prefix, $config);
});
```

A few things worth calling out:

**Only `select()` is overridden.** Writes are never silently redirected. We'll get to why in a minute.

**Only connection-level errors trigger fallback.** A syntax error or a missing column should still bubble up — those aren't a "replica is down" problem.

**The warning is logged once per request.** This matters more than you'd expect. A single `User::paginate()` call runs at least two queries (`COUNT(*)` and the page itself). Add a couple of debug queries and you're up to four fallback warnings per request. Multiply by traffic and your log aggregator is on fire. One log line per request is enough — alerting can pick up the rest.

## The Second Failure: Primary Down

The replica being down is annoying. The primary being down is dangerous, because there's a tempting shortcut: "just write to the replica until the primary's back."

Don't do that. Ever.

Here's what happens:

```
Before:  Primary = A           Replica = A
During:  Primary = A (offline) Replica = A + B  (writes redirected)
After:   Primary = A           Replica = A + B  ← diverged
```

Now you have two databases that disagree about reality. There's no automatic way to merge them. Your replication is broken. Some users see the new data, others don't. This is **split brain**, and it's how databases turn into incident postmortems.

The correct behaviour when the primary is down is: stop accepting writes. Serve reads from the replica, return 503 for writes. The system is degraded but consistent.

A middleware handles this cleanly:

```php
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

GETs pass through. Writes briefly probe the primary PDO; if it can't connect, the request short-circuits with a 503 instead of crashing somewhere deep in a controller with a half-finished transaction.

Register it globally in `bootstrap/app.php` and you're done.

## Testing the Failure Modes

A quick way to confirm Laravel is actually reading from the replica:

```php
$meta = DB::select("SELECT @@server_id as server_id, @@hostname as host")[0];
logger()->info('DB DEBUG', (array) $meta);
```

`server_id = 1` is the primary; `server_id = 2` is the replica. Remove this once you've confirmed it works — it's noisy.

Then run through the scenarios:

```bash
# Replica down — reads should fall back, writes should succeed
docker stop mysql-replica

# Primary down — reads should still work, writes return 503
docker start mysql-replica
docker stop mysql-primary

# Both down — app is unavailable, as expected
docker stop mysql-primary mysql-replica
```

The final matrix:

| Scenario                | Reads              | Writes  |
| ----------------------- | ------------------ | ------- |
| Primary up, Replica up  | Replica            | Primary |
| Replica down            | Primary (fallback) | Primary |
| Primary down            | Replica            | Blocked |
| Both down               | Fail               | Fail    |

## Should You Run This in Production?

Honestly, probably not exactly like this.

Application-level fallback is fantastic for learning. You understand every moving piece. You can debug it. But in production, failover is usually pushed down a layer:

```
Laravel → ProxySQL / HAProxy / MySQL Router → Primary / Replicas
```

The proxy handles health checks, routes queries, manages connection pooling, and orchestrates failover (including the hard part — promoting a replica to primary when the primary is genuinely gone, not just briefly unreachable). Your application code stays simple and stays focused on application concerns.

That said, the application-level version isn't wrong. For small deployments, single-replica setups, or as a defensive layer underneath a proxy, the fallback class earns its keep. The middleware is worth keeping regardless — read-only mode is a real production state and your app should know how to express it.

## What This Actually Teaches

If you build this end-to-end, you'll have touched:

- MySQL binlog replication and how it actually works
- Laravel's read/write splitting and the `sticky` flag
- Extending Laravel's connection layer cleanly
- Graceful degradation as a design principle
- Why split-brain is the boogeyman of distributed databases
- The difference between "the database is down" and "the database is degraded"

The last one is the most useful mental shift. Databases don't just fail in a single way. They fail partially, asymmetrically, and at the worst times. The job isn't to prevent failure — it's to keep the failure modes predictable and the data correct.

Replication plus fallback plus read-only mode is one small step in that direction. Worth doing, and worth understanding before you reach for a proxy and let it become magic.

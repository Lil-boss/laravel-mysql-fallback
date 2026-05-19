<?php

namespace App\Database;

use Illuminate\Database\MySqlConnection;
use Throwable;

class FallbackMySqlConnection extends MySqlConnection
{
    protected bool $hasLoggedReplicaFailure = false;

    /**
     * @throws Throwable
     */
    public function select($query, $bindings = [], $useReadPdo = true): array
    {
        try {
            return parent::select($query, $bindings, $useReadPdo);
        } catch (\Throwable $e) {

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

    private function isConnectionFailure(\Throwable $e): bool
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

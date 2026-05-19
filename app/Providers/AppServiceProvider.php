<?php

namespace App\Providers;

use App\Database\FallbackMySqlConnection;
use Illuminate\Database\Connection;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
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
}

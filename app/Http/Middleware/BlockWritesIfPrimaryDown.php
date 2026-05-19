<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

class BlockWritesIfPrimaryDown
{
    public function handle($request, Closure $next)
    {
        if (! in_array($request->method(), [
            'POST',
            'PUT',
            'PATCH',
            'DELETE',
        ])) {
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

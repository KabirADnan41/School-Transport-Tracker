<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureProviderScope
{
    public function handle(Request $request, Closure $next)
    {
        return $next($request);
    }
}

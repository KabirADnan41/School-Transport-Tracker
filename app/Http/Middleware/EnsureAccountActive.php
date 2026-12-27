<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Deactivating a user or their provider ends open sessions too, not only new sign-ins. */
class EnsureAccountActive
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->user()->canSignIn()) {
            return $next($request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $message = 'This account is inactive. Please contact your transport provider.';
        abort_if($request->expectsJson(), 401, $message);

        return redirect()->route('login')->withErrors(['login' => $message]);
    }
}

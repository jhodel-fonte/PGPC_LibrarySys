<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureEmailVerified
{
    public function handle(Request $request, Closure $next)
    {
        $account = $request->user();
        if (! $account) return redirect()->guest(route('login'));
        if ($account->hasVerifiedEmail()) return $next($request);
        $route = $account->isStudent() && $account->setup_email_required ? 'student.setup'
            : ($account->isStudent() && $account->student?->contact_verification_required ? 'student.contact.verify' : 'verification.notice');
        return $request->expectsJson()
            ? response()->json(['message' => 'Verify your email address to continue.', 'redirect' => route($route)], 403)
            : redirect()->route($route);
    }
}

<?php

namespace App\Http\Middleware;

use App\Services\DatabaseIdentity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetDatabaseIdentity
{
    public function handle(Request $request, Closure $next): Response
    {
        return DatabaseIdentity::forActor($request->user(), fn () => $next($request));
    }
}

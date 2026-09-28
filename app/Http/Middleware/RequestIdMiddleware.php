<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;

class RequestIdMiddleware
{
    public function handle(Request $request, Closure $next): mixed
    {
        $requestId = (string) Str::uuid();

        $request->attributes->set('request_id', $requestId);
        $request->headers->set('X-Request-Id', $requestId);
        Context::add('request_id', $requestId);

        if ($request->route() !== null) {
            Context::add('route', $request->route()->uri());
        }

        Context::add('method', $request->method());

        $response = $next($request);

        $response->headers->set('X-Request-Id', $requestId);
        $response->headers->set('X-Correlation-Id', $requestId);

        return $response;
    }
}

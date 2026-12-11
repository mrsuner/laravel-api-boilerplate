<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class NormalizeAuthEmail
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/v1/auth/*', 'internal/admin/v1/auth/*') && is_string($request->input('email'))) {
            $request->merge(['email' => User::normalizeEmail($request->input('email'))]);
        }

        return $next($request);
    }
}

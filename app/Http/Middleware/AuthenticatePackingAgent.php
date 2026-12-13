<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Packing\Models\PackingAgent;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A recording service signs in with its key in the Authorization header.
 * A key that is unknown, or an agent switched off, is turned away.
 */
class AuthenticatePackingAgent
{
    public function handle(Request $request, Closure $next): Response
    {
        $agent = PackingAgent::findByKey((string) $request->bearerToken());

        if ($agent === null || ! $agent->is_active) {
            return response()->json(['message' => 'Unknown or switched-off recording service key.'], 401);
        }

        $request->attributes->set('packing_agent', $agent);

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use App\Models\Company;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Identifies the company whose VSDC bridge agent is calling, from its bearer token.
 * Each company has its own token, so an agent can only see and answer its own company's requests.
 */
class AuthenticateVsdcBridge
{
    public function handle(Request $request, Closure $next): Response
    {
        $company = Company::findByVsdcBridgeToken((string) $request->bearerToken());

        if (! $company) {
            return response()->json(['message' => 'Unknown bridge token.'], Response::HTTP_UNAUTHORIZED);
        }

        if (! $company->usesVsdcBridge()) {
            return response()->json(['message' => 'This company is not set to use a VSDC bridge.'], Response::HTTP_FORBIDDEN);
        }

        $request->attributes->set('vsdcCompany', $company);

        return $next($request);
    }
}

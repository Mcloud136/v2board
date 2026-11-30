<?php

namespace App\Http\Middleware;

use App\Exceptions\ServerApiException;
use App\Services\NodeApiAuthentication;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class NodeApiAuth
{
    public function handle(Request $request, Closure $next, ?string $defaultNodeType = null)
    {
        try {
            [$nodeType, $nodeId, $credential, $legacy] = NodeApiAuthentication::authenticate($request, $defaultNodeType);
        } catch (ValidationException $e) {
            throw new ServerApiException((string)collect($e->errors())->flatten()->first());
        }
        $request->attributes->set('node_api_identity', [
            'node_type' => $nodeType,
            'node_id' => $nodeId,
            'credential' => $credential,
            'legacy' => $legacy,
        ]);
        return $next($request);
    }
}

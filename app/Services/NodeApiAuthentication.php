<?php

namespace App\Services;

use App\Models\NodeApiCredential;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NodeApiAuthentication
{
    public static function authenticate(Request $request, ?string $defaultNodeType = null): array
    {
        $token = $request->input('token');
        if (!is_string($token) || $token === '') {
            throw ValidationException::withMessages(['token' => 'token is null']);
        }
        $nodeType = self::nodeType($request->input('node_type', $defaultNodeType));
        $nodeId = $request->input('node_id');
        if (!is_scalar($nodeId) || !ctype_digit((string)$nodeId) || (int)$nodeId < 1) {
            throw ValidationException::withMessages(['node_id' => 'invalid node_id']);
        }
        $nodeId = (int)$nodeId;
        $hash = hash('sha256', $token);
        $credential = NodeApiCredential::where('node_type', $nodeType)
            ->where('node_id', $nodeId)
            ->where('token_hash', $hash)
            ->where('status', NodeApiCredential::STATUS_ACTIVE)
            ->first();
        if ($credential) {
            return [$nodeType, $nodeId, $credential, false];
        }

        $legacy = (string)config('v2board.server_token', '');
        $allowLegacy = config('v2board.server_api_allow_legacy_token', env('SERVER_API_ALLOW_LEGACY_TOKEN', true));
        $allowLegacy = filter_var($allowLegacy, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool)$allowLegacy;
        if ($nodeType === 'v2node') {
            $allowLegacyV2node = config('v2board.server_api_allow_legacy_token_v2node', false);
            $allowLegacyV2node = filter_var($allowLegacyV2node, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool)$allowLegacyV2node;
            $allowLegacy = $allowLegacy && $allowLegacyV2node;
        }
        if ($allowLegacy
            && $legacy !== '' && hash_equals($legacy, $token)) {
            return [$nodeType, $nodeId, null, true];
        }
        throw ValidationException::withMessages(['token' => 'token is error']);
    }

    public static function createOrRotate(Model $node, bool $rotate = false, string $nodeType = 'v2node'): array
    {
        return DB::transaction(function () use ($node, $rotate, $nodeType) {
            $active = NodeApiCredential::where('node_type', $nodeType)
                ->where('node_id', $node->id)
                ->where('status', NodeApiCredential::STATUS_ACTIVE)
                ->lockForUpdate()
                ->first();
            if ($active && !$rotate) {
                throw ValidationException::withMessages(['token' => 'active node token already exists']);
            }
            $now = time();
            if ($active) {
                $active->update([
                    'status' => NodeApiCredential::STATUS_REVOKED,
                    'revoked_at' => $now,
                    'rotated_at' => $now,
                ]);
            }
            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $credential = NodeApiCredential::create([
                'node_type' => $nodeType,
                'node_id' => $node->id,
                'token_hash' => hash('sha256', $token),
                'status' => NodeApiCredential::STATUS_ACTIVE,
                'created_at' => $now,
                'rotated_at' => $now,
                'revoked_at' => null,
            ]);
            return [$credential, $token];
        });
    }

    public static function revoke(Model $node, string $nodeType = 'v2node'): void
    {
        NodeApiCredential::where('node_type', $nodeType)
            ->where('node_id', $node->id)
            ->where('status', NodeApiCredential::STATUS_ACTIVE)
            ->update([
                'status' => NodeApiCredential::STATUS_REVOKED,
                'revoked_at' => time(),
            ]);
    }

    public static function activeCredential(Model|array $node, string $nodeType = 'v2node'): ?NodeApiCredential
    {
        $nodeId = $node instanceof Model ? $node->id : $node['id'];
        return NodeApiCredential::where('node_type', $nodeType)
            ->where('node_id', $nodeId)
            ->where('status', NodeApiCredential::STATUS_ACTIVE)
            ->first();
    }

    private static function nodeType($type): string
    {
        if ($type === 'v2ray') $type = 'vmess';
        if ($type === 'hysteria2') $type = 'hysteria';
        if (!is_string($type) || !isset(ServerService::SERVER_MODELS[$type])) {
            throw ValidationException::withMessages(['node_type' => 'invalid node_type']);
        }
        return $type;
    }
}

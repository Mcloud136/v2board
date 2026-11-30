<?php

namespace App\Services;

use App\Models\ServerV2node;
use App\Utils\Helper;
use Illuminate\Validation\ValidationException;

/**
 * Per-node WebSocket capability configuration. Secrets live only in
 * ServerV2node.network_settings and are never part of the public server model.
 */
class CapabilityService
{
    private const HEADER_PATTERN = "/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/";
    private const GRACE_SECONDS = 86400;

    public static function defaults(): array
    {
        return [
            'version' => 1,
            'mode' => 'off',
            'header' => 'X-Wxmuma-Capability',
            'max_ttl_sec' => 300,
            'clock_skew_sec' => 120,
            'node_id' => null,
            'current' => null,
            'previous' => null,
            'revoked' => false,
        ];
    }

    public static function newKey(?string $kid = null): array
    {
        return [
            'kid' => $kid ?? 'k' . bin2hex(random_bytes(8)),
            'secret' => Helper::base64EncodeUrlSafe(random_bytes(32)),
            'created_at' => time(),
        ];
    }

    public static function normalize(array $capability, bool $createKey = true): array
    {
        $result = array_merge(self::defaults(), $capability);
        $result['version'] = max(1, (int)($result['version'] ?? 1));
        $result['mode'] = $result['mode'] ?? 'off';
        $result['header'] = $result['header'] ?? 'X-Wxmuma-Capability';
        $result['max_ttl_sec'] = (int)($result['max_ttl_sec'] ?? 300);
        $result['clock_skew_sec'] = (int)($result['clock_skew_sec'] ?? 120);
        $result['revoked'] = (bool)($result['revoked'] ?? false);

        $rawNodeId = $result['node_id'] ?? null;
        if ($rawNodeId !== null) {
            if (!is_int($rawNodeId) && !(is_string($rawNodeId) && ctype_digit($rawNodeId))) {
                throw ValidationException::withMessages(['capability.node_id' => 'invalid capability node id']);
            }
            $result['node_id'] = (int)$rawNodeId;
            if ($result['node_id'] < 1) {
                throw ValidationException::withMessages(['capability.node_id' => 'invalid capability node id']);
            }
        } else {
            $result['node_id'] = null;
        }
        if (!in_array($result['mode'], ['off', 'optional', 'required'], true)) {
            throw ValidationException::withMessages(['capability.mode' => 'invalid capability mode']);
        }
        if (!is_string($result['header']) || !preg_match(self::HEADER_PATTERN, $result['header'])) {
            throw ValidationException::withMessages(['capability.header' => 'invalid capability header']);
        }
        if ($result['max_ttl_sec'] < 1 || $result['max_ttl_sec'] > 3600
            || $result['clock_skew_sec'] < 0 || $result['clock_skew_sec'] > 3600) {
            throw ValidationException::withMessages(['capability' => 'invalid capability time bounds']);
        }

        foreach (['current', 'previous'] as $slot) {
            $key = $result[$slot] ?? null;
            if ($key === null) continue;
            if (!is_array($key) || !is_string($key['kid'] ?? null)
                || $key['kid'] === '' || strlen($key['kid']) > 64
                || preg_match('/[\x00-\x1f\x7f]/', $key['kid'])
                || !is_string($key['secret'] ?? null)
                || strlen(self::decodeSecret($key['secret'])) !== 32) {
                throw ValidationException::withMessages(["capability.{$slot}" => 'invalid capability key']);
            }
            $key['created_at'] = (int)($key['created_at'] ?? time());
            $result[$slot] = $key;
        }

        if (!empty($result['revoked'])) {
            $result['current'] = null;
            $result['previous'] = null;
        } elseif ($createKey && $result['current'] === null) {
            $result['current'] = self::newKey();
        }

        $previous = $result['previous'] ?? null;
        if ($previous && (int)($result['previous_valid_until'] ?? 0) <= time()) {
            $result['previous'] = null;
        }
        return $result;
    }

    public static function applyToSettings(array $settings, array $capability): array
    {
        $settings['capability'] = self::normalize($capability);
        return $settings;
    }

    /** Resolve the owning node once, with a hard bound for corrupt parent chains. */
    public static function canonicalNode(ServerV2node $node): ServerV2node
    {
        $seen = [(int)$node->id => true];
        while ($node->parent_id) {
            $parent = ServerV2node::find($node->parent_id);
            if (!$parent || isset($seen[(int)$parent->id])) {
                throw ValidationException::withMessages(['parent_id' => 'invalid v2node parent chain']);
            }
            $seen[(int)$parent->id] = true;
            $node = $parent;
        }
        return $node;
    }

    public static function capabilityForNode(ServerV2node $node): array
    {
        $owner = ServerV2node::findOrFail(self::canonicalNode($node)->id);
        $settings = $owner->network_settings ?? [];
        $capability = $settings['capability'] ?? null;
        if (!is_array($capability)) {
            // Lazy migration for nodes created before capability support.
            $capability = self::normalize(self::defaults());
            $settings['capability'] = $capability;
            $owner->network_settings = $settings;
            $owner->save();
        }
        $capability = self::normalize($capability);
        $capability['node_id'] = (int)$owner->id;
        return $capability;
    }

    public static function saveSettings(ServerV2node $node, array $settings): array
    {
        $owner = self::canonicalNode($node);
        $ownerSettings = $owner->network_settings ?? [];
        $existing = self::normalize($ownerSettings['capability'] ?? self::defaults());
        $incoming = $settings['capability'] ?? [];
        // Secrets are lifecycle-managed; ordinary node edits cannot replace them.
        $capability = array_merge($existing, array_intersect_key($incoming, array_flip([
            'mode', 'header', 'max_ttl_sec', 'clock_skew_sec',
        ])));
        $ownerSettings['capability'] = self::normalize($capability);
        $owner->network_settings = $ownerSettings;
        return $ownerSettings;
    }

    public static function rotate(ServerV2node $node): array
    {
        $owner = self::canonicalNode($node);
        $settings = $owner->network_settings ?? [];
        $current = self::normalize($settings['capability'] ?? self::defaults());
        $previous = $current['current'] ? array_merge($current['current'], ['retired_at' => time()]) : null;
        $settings['capability'] = array_merge($current, [
            'version' => $current['version'] + 1,
            'current' => self::newKey(),
            'previous' => $previous,
            'previous_valid_until' => time() + self::GRACE_SECONDS,
            'revoked' => false,
            'rotated_at' => time(),
        ]);
        $settings['capability'] = self::normalize($settings['capability']);
        $owner->network_settings = $settings;
        return $settings['capability'];
    }

    public static function revoke(ServerV2node $node): array
    {
        $owner = self::canonicalNode($node);
        $settings = $owner->network_settings ?? [];
        $current = self::normalize($settings['capability'] ?? self::defaults());
        // Clearing both keys makes emergency revocation override the grace period.
        $settings['capability'] = array_merge($current, [
            'version' => $current['version'] + 1,
            'current' => null,
            'previous' => null,
            'previous_valid_until' => null,
            'revoked' => true,
            'revoked_at' => time(),
        ]);
        $settings['capability'] = self::normalize($settings['capability'], false);
        $owner->network_settings = $settings;
        return $settings['capability'];
    }

    public static function masked(array $capability): array
    {
        $result = self::normalize($capability, false);
        foreach (['current', 'previous'] as $slot) {
            if (isset($result[$slot])) {
                $result[$slot]['secret'] = '********';
            }
        }
        return $result;
    }

    public static function subscriptionEntry(ServerV2node $node): ?array
    {
        $owner = self::canonicalNode($node);
        $capability = self::capabilityForNode($owner);
        if ($capability['revoked'] || $capability['mode'] === 'off' || !isset($capability['current'])) return null;
        $ownerId = (int)$owner->id;
        return [
            'node_id' => $ownerId,
            'node_name' => $node->name,
            'secret_ref' => 'node-' . $ownerId,
            'version' => $capability['version'],
            'mode' => $capability['mode'],
            'header' => $capability['header'],
            'max_ttl_sec' => $capability['max_ttl_sec'],
            'clock_skew_sec' => $capability['clock_skew_sec'],
            'kid' => $capability['current']['kid'],
            'secret' => $capability['current']['secret'],
            'current' => $capability['current'],
            'previous' => $capability['previous'],
        ];
    }

    public static function stripSecrets(array $server): array
    {
        if (isset($server['network_settings']['capability'])) {
            unset($server['network_settings']['capability']);
        }
        unset($server['capability']);
        return $server;
    }

    private static function decodeSecret(string $secret): string
    {
        $decoded = base64_decode(strtr($secret, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }
}

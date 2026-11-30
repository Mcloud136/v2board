<?php

namespace Tests\Feature;

use App\Models\NodeApiCredential;
use App\Models\ServerV2node;
use App\Models\User;
use App\Services\CapabilityService;
use App\Services\NodeApiAuthentication;
use App\Services\ServerService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class CapabilityAndNodeApiTest extends TestCase
{
    private const SECRET = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8';
    private string $adminPrefix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminPrefix = config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key'))));
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'v2board.server_token' => 'legacy-server-token-1234567890',
            'v2board.server_api_allow_legacy_token' => true,
            'v2board.server_api_allow_legacy_token_v2node' => true,
            'v2board.show_info_to_server_enable' => 0,
            'v2board.subscribe_path' => null,
        ]);
        Cache::flush();
        $this->createSchema();
        $this->withoutMiddleware([\App\Http\Middleware\Admin::class, \App\Http\Middleware\RequestLog::class]);
    }

    public function test_node_config_contains_full_secret_and_child_inherits_parent(): void
    {
        $parent = $this->node('parent');
        $child = $this->node('child', ['parent_id' => $parent->id]);
        $response = $this->getJson("/api/v2/server/config?token=legacy-server-token-1234567890&node_id={$parent->id}");
        $response->assertOk()->assertJsonPath('network_settings.capability.current.secret', self::SECRET)
            ->assertJsonPath('network_settings.capability.mode', 'optional')
            ->assertJsonPath('network_settings.capability.node_id', $parent->id)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson("/api/v2/server/config?token=legacy-server-token-1234567890&node_id={$child->id}")
            ->assertOk()->assertJsonPath('network_settings.capability.current.kid', 'parent-key')
            ->assertJsonPath('network_settings.capability.current.secret', self::SECRET)
            ->assertJsonPath('network_settings.capability.node_id', $parent->id);
    }

    public function test_legacy_node_lazily_gets_stable_capability_without_losing_ws_settings(): void
    {
        $node = $this->node('legacy', ['network_settings' => ['path' => '/cdn-api']]);
        $first = CapabilityService::capabilityForNode($node);
        $second = CapabilityService::capabilityForNode($node);
        $this->assertSame($first['current']['secret'], $second['current']['secret']);
        $node->refresh();
        $this->assertSame('/cdn-api', $node->network_settings['path']);
        $this->assertSame($first['current']['secret'], $node->network_settings['capability']['current']['secret']);
    }

    public function test_capability_node_id_must_be_positive(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        CapabilityService::normalize(['node_id' => 0]);
    }

    public function test_generic_and_user_api_subscriptions_never_contain_secret(): void
    {
        $node = $this->node('node-a');
        $user = $this->user();
        $generic = (new ServerService())->getAvailableServers($user);
        $this->assertStringNotContainsString(self::SECRET, json_encode($generic));
        $this->assertArrayNotHasKey('capability', $generic[0]['network_settings']);

        $servers = (new ServerService())->getAvailableServers($user, true);
        $yaml = (new \App\Protocols\ClashMeta($user->toArray(), $servers))->handle();
        $this->assertStringNotContainsString(self::SECRET, $yaml);
        $this->assertArrayNotHasKey('x-wxmuma-capability', Yaml::parse($yaml));
        $this->assertSame($node->id, $servers[0]['id']);
    }

    public function test_private_subscription_contains_secret_and_is_no_store(): void
    {
        $node = $this->node('node-a');
        $user = $this->user(true);
        $response = $this->get("/api/v1/client/subscribe?token={$user->token}&flag=meta", [
            'X-Mcloud-Client' => 'McloudClient',
            'User-Agent' => 'clash-meta/1.18.0',
        ])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $config = Yaml::parse($response->getContent());
        $this->assertSame(self::SECRET, $config['proxies'][0]['capability']['secret']);
        $this->assertSame($node->id, $config['proxies'][0]['capability']['node_id']);
        $this->assertSame('node-' . $node->id, $config['proxies'][0]['capability']['secret_ref']);
        $this->assertSame('X-Wxmuma-Capability', $config['proxies'][0]['capability']['header']);
        $this->assertSame(300, $config['proxies'][0]['capability']['max_ttl_sec']);
        $this->assertSame(120, $config['proxies'][0]['capability']['clock_skew_sec']);
        $this->assertSame(['http/1.1'], $config['proxies'][0]['alpn']);
        $this->assertTrue($config['proxies'][0]['require-alpn']);
        $this->assertArrayNotHasKey('x-wxmuma-capability', $config);
    }

    public function test_mclash_private_subscription_is_recognized(): void
    {
        $this->node('node-a');
        $user = $this->user(true);
        foreach ([
            ['User-Agent' => 'Mclash/1.0.0 clash-verge Platform/Windows'],
            ['X-Mclash-Client' => 'MClash', 'User-Agent' => 'clash-meta/1.18.0'],
        ] as $headers) {
            $response = $this->get("/api/v1/client/subscribe?token={$user->token}&flag=meta", $headers)
                ->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private');
            $config = Yaml::parse($response->getContent());
            $this->assertSame(self::SECRET, $config['proxies'][0]['capability']['secret']);
            $this->assertSame(['http/1.1'], $config['proxies'][0]['alpn']);
            $this->assertTrue($config['proxies'][0]['require-alpn']);
        }
        $withoutFlag = $this->get("/api/v1/client/subscribe?token={$user->token}", [
            'User-Agent' => 'Mclash/1.0.0 clash-verge Platform/Windows',
        ])->assertOk();
        $this->assertSame(self::SECRET, Yaml::parse($withoutFlag->getContent())['proxies'][0]['capability']['secret']);
    }

    public function test_private_child_subscription_uses_parent_node_identity(): void
    {
        $parent = $this->node('parent');
        $child = $this->node('child', ['parent_id' => $parent->id]);
        $user = $this->user(true);
        $response = $this->get("/api/v1/client/subscribe?token={$user->token}&flag=meta", [
            'X-Mcloud-Client' => 'McloudClient',
            'User-Agent' => 'clash-meta/1.18.0',
        ])->assertOk();
        $config = Yaml::parse($response->getContent());
        $byName = collect($config['proxies'])->keyBy('name');
        $this->assertSame($parent->id, $byName['child']['capability']['node_id']);
        $this->assertSame('node-' . $parent->id, $byName['child']['capability']['secret_ref']);
        $this->assertSame(self::SECRET, $byName['child']['capability']['secret']);
    }

    public function test_private_subscription_omits_capability_when_mode_is_off(): void
    {
        $node = $this->node('node-a', ['network_settings' => [
            'path' => '/cdn-api',
            'headers' => ['Host' => 'node-a.example.com'],
            'capability' => array_merge(CapabilityService::defaults(), [
                'mode' => 'off',
                'current' => ['kid' => 'parent-key', 'secret' => self::SECRET, 'created_at' => time()],
            ]),
        ]]);
        $user = $this->user(true);
        $response = $this->get("/api/v1/client/subscribe?token={$user->token}&flag=meta", [
            'X-Mcloud-Client' => 'McloudClient',
            'User-Agent' => 'clash-meta/1.18.0',
        ])->assertOk();
        $config = Yaml::parse($response->getContent());
        $this->assertArrayNotHasKey('capability', $config['proxies'][0]);
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
    }

    public function test_generic_subscription_does_not_contain_secret(): void
    {
        $user = $this->user(true);
        $response = $this->get("/api/v1/client/subscribe?token={$user->token}&flag=meta", [
            'User-Agent' => 'clash-meta/1.18.0',
        ])->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $this->assertArrayNotHasKey('x-wxmuma-capability', Yaml::parse($response->getContent()));
    }

    public function test_v2node_raw_models_are_not_cached(): void
    {
        $this->node('node-a');
        $user = $this->user();
        (new ServerService())->getAvailableV2node($user, true);
        (new ServerService())->getAllV2node();
        $this->assertFalse(Cache::has('v2board_servers_v2node_v0'));
    }

    public function test_admin_capability_list_is_masked(): void
    {
        $node = $this->node('node-a');
        $response = $this->getJson('/api/v1/' . $this->adminPrefix . '/server/v2node/capability?server_id=' . $node->id)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame('********', $response->json('data.current.secret'));
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $list = (new ServerService())->getAllV2node();
        $this->assertSame('********', $list[0]['network_settings']['capability']['current']['secret']);
        $this->assertStringNotContainsString(self::SECRET, json_encode($list));
        $this->assertStringNotContainsString('legacy-server-token', $list[0]['install_command']);
    }

    public function test_node_a_token_cannot_read_node_b_or_forge_push(): void
    {
        $a = $this->node('node-a');
        $b = $this->node('node-b');
        [$credential, $token] = NodeApiAuthentication::createOrRotate($a);
        $this->assertNotSame($token, NodeApiCredential::find($credential->id)->token_hash);
        $this->getJson("/api/v2/server/config?token={$token}&node_id={$a->id}")->assertOk();
        $this->getJson("/api/v2/server/config?token={$token}&node_id={$b->id}")
            ->assertOk()->assertJsonPath('status', 'fail');
        $this->postJson("/api/v1/server/uniproxy/push?token={$token}&node_id={$b->id}&node_type=v2node", [])
            ->assertOk()->assertJsonPath('status', 'fail');
        $this->getJson("/api/v1/server/uniproxy/user?token={$token}&node_id={$a->id}&node_type=v2node")
            ->assertOk()->assertJsonStructure(['users']);
    }

    public function test_admin_credential_api_issues_rotates_revokes_and_masks(): void
    {
        $node = $this->node('node-a');
        $url = '/api/v1/' . $this->adminPrefix . '/server/v2node/credential';
        $first = $this->postJson($url, ['server_id' => $node->id, 'action' => 'create'])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data.token');
        $this->assertNotEmpty($first);
        $this->assertSame('********', (new ServerService())->getAllV2node()[0]['node_api_token']);
        $second = $this->postJson($url, ['server_id' => $node->id, 'action' => 'rotate'])
            ->assertOk()->json('data.token');
        $this->assertNotSame($first, $second);
        $this->getJson("/api/v2/server/config?token={$first}&node_id={$node->id}")
            ->assertJsonPath('status', 'fail');
        $this->getJson("/api/v2/server/config?token={$second}&node_id={$node->id}")->assertOk();
        $this->postJson($url, ['server_id' => $node->id, 'action' => 'revoke'])->assertOk();
        $this->getJson("/api/v2/server/config?token={$second}&node_id={$node->id}")
            ->assertJsonPath('status', 'fail');
    }

    public function test_generic_credential_api_supports_non_v2node_for_strict_mode_migration(): void
    {
        $nodeId = \Illuminate\Support\Facades\DB::table('v2_server_vmess')->insertGetId([
            'group_id' => json_encode([0]), 'show' => 1, 'sort' => 1,
        ]);
        $response = $this->postJson('/api/v1/' . $this->adminPrefix . '/server/credential', [
            'server_id' => $nodeId, 'node_type' => 'vmess', 'action' => 'create',
        ])->assertOk();
        $token = $response->json('data.token');
        $this->getJson("/api/v1/server/uniproxy/user?token={$token}&node_id={$nodeId}&node_type=vmess")
            ->assertOk()->assertJsonStructure(['users']);
    }

    public function test_legacy_token_can_be_disabled(): void
    {
        $node = $this->node('node-a');
        config(['v2board.server_api_allow_legacy_token' => true]);
        $this->getJson("/api/v2/server/config?token=legacy-server-token-1234567890&node_id={$node->id}")->assertOk();
        config(['v2board.server_api_allow_legacy_token' => false]);
        $this->getJson("/api/v2/server/config?token=legacy-server-token-1234567890&node_id={$node->id}")
            ->assertOk()->assertJsonPath('status', 'fail');
        config(['v2board.server_api_allow_legacy_token' => 'false']);
        $this->getJson("/api/v2/server/config?token=legacy-server-token-1234567890&node_id={$node->id}")
            ->assertOk()->assertJsonPath('status', 'fail');
    }

    public function test_v2node_legacy_token_is_denied_independently_from_other_protocols(): void
    {
        $node = $this->node('node-a');
        config([
            'v2board.server_api_allow_legacy_token' => true,
            'v2board.server_api_allow_legacy_token_v2node' => false,
        ]);
        $this->getJson("/api/v2/server/config?token=legacy-server-token-1234567890&node_id={$node->id}")
            ->assertOk()->assertJsonPath('status', 'fail');

        $vmessId = \Illuminate\Support\Facades\DB::table('v2_server_vmess')->insertGetId([
            'group_id' => json_encode([0]), 'show' => 1, 'sort' => 1,
        ]);
        $this->getJson("/api/v1/server/uniproxy/user?token=legacy-server-token-1234567890&node_id={$vmessId}&node_type=vmess")
            ->assertOk()->assertJsonStructure(['users']);
    }

    public function test_control_plane_token_rotation_and_revocation(): void
    {
        $node = $this->node('node-a');
        [, $first] = NodeApiAuthentication::createOrRotate($node);
        [, $second] = NodeApiAuthentication::createOrRotate($node, true);
        $this->assertNotSame($first, $second);
        $this->getJson("/api/v2/server/config?token={$first}&node_id={$node->id}")
            ->assertOk()->assertJsonPath('status', 'fail');
        $this->getJson("/api/v2/server/config?token={$second}&node_id={$node->id}")->assertOk();
        NodeApiAuthentication::revoke($node);
        $this->getJson("/api/v2/server/config?token={$second}&node_id={$node->id}")
            ->assertOk()->assertJsonPath('status', 'fail');
        $this->assertSame(0, NodeApiCredential::where('status', 'active')->count());
        $this->assertSame(2, NodeApiCredential::where('status', 'revoked')->count());
    }

    public function test_capability_rotation_previous_and_emergency_revocation(): void
    {
        $node = $this->node('node-a');
        $old = self::SECRET;
        $response = $this->postJson('/api/v1/' . $this->adminPrefix . '/server/v2node/capability', [
            'server_id' => $node->id,
            'action' => 'rotate',
        ])->assertOk();
        $masked = $response->json('data');
        $this->assertSame('********', $masked['current']['secret']);
        $this->assertSame('********', $masked['previous']['secret']);
        $node->refresh();
        $rotated = $node->network_settings['capability'];
        $this->assertNotSame($old, $rotated['current']['secret']);
        $this->assertSame($old, $rotated['previous']['secret']);
        $this->assertSame(2, $rotated['version']);

        $this->postJson('/api/v1/' . $this->adminPrefix . '/server/v2node/capability', [
            'server_id' => $node->id,
            'action' => 'revoke',
        ])->assertOk();
        $node->refresh();
        $revoked = $node->network_settings['capability'];
        $this->assertTrue($revoked['revoked']);
        $this->assertNull($revoked['current']);
        $this->assertNull($revoked['previous']);
        $this->assertNull(CapabilityService::subscriptionEntry($node));
    }

    public function test_capability_version_invalidates_subscription_cache(): void
    {
        $node = $this->node('node-a');
        $user = $this->user();
        $before = (new ServerService())->getAvailableServers($user, true);
        $this->assertSame(self::SECRET, $before[0]['capability']['current']['secret']);
        CapabilityService::rotate($node);
        $node->save();
        ServerService::flushServersCache('v2node');
        $after = (new ServerService())->getAvailableServers($user, true);
        $this->assertNotSame(self::SECRET, $after[0]['capability']['current']['secret']);
    }

    private function node(string $name, array $overrides = []): ServerV2node
    {
        return ServerV2node::create(array_merge([
            'group_id' => [0], 'name' => $name, 'host' => "{$name}.example.com",
            'listen_ip' => '127.0.0.1', 'port' => '443', 'server_port' => 443,
            'rate' => '1.0', 'show' => 1, 'sort' => 1, 'protocol' => 'vless',
            'tls' => 1, 'tls_settings' => ['server_name' => "{$name}.example.com"],
            'network' => 'ws', 'network_settings' => [
                'path' => '/cdn-api', 'headers' => ['Host' => "{$name}.example.com"],
                'capability' => array_merge(CapabilityService::defaults(), [
                    'mode' => 'optional',
                    'current' => ['kid' => 'parent-key', 'secret' => self::SECRET, 'created_at' => time()],
                ]),
            ],
            'up_mbps' => 0, 'down_mbps' => 0, 'zero_rtt_handshake' => 0,
        ], $overrides));
    }

    private function user(bool $persist = false): User
    {
        $user = new User([
            'group_id' => 0, 'uuid' => '00000000-0000-4000-8000-000000000001',
            'u' => 0, 'd' => 0, 'transfer_enable' => 1000000,
            'expired_at' => time() + 3600, 'banned' => 0,
            'token' => 'subscription-token-1234567890abcdef',
        ]);
        if ($persist) {
            $user->email = 'test@example.com';
            $user->save();
        }
        return $user;
    }

    private function createSchema(): void
    {
        Schema::create('v2_server_v2node', function (Blueprint $table) {
            $table->increments('id');
            foreach (['group_id', 'route_id', 'name', 'host', 'listen_ip', 'port', 'tags', 'rate', 'protocol',
                'tls_settings', 'flow', 'network', 'network_settings', 'encryption', 'encryption_settings',
                'udp_relay_mode', 'congestion_control', 'cipher', 'obfs', 'obfs_password', 'padding_scheme'] as $column) {
                $table->text($column)->nullable();
            }
            foreach (['parent_id', 'server_port', 'tls', 'disable_sni', 'zero_rtt_handshake', 'up_mbps',
                'down_mbps', 'show', 'sort', 'created_at', 'updated_at'] as $column) {
                $table->integer($column)->nullable();
            }
        });
        foreach (array_keys(ServerService::SERVER_MODELS) as $type) {
            if ($type === 'v2node') continue;
            Schema::create('v2_server_' . $type, function (Blueprint $table) {
                $table->increments('id');
                $table->integer('sort')->nullable();
                $table->integer('show')->default(0);
                $table->text('group_id')->nullable();
                $table->integer('parent_id')->nullable();
                $table->integer('updated_at')->nullable();
            });
        }
        Schema::create('v2_user', function (Blueprint $table) {
            $table->increments('id');
            $table->string('email')->nullable();
            $table->string('uuid')->nullable();
            $table->string('token')->nullable();
            $table->integer('group_id')->nullable();
            $table->bigInteger('u')->default(0);
            $table->bigInteger('d')->default(0);
            $table->bigInteger('transfer_enable')->default(0);
            $table->bigInteger('expired_at')->nullable();
            $table->integer('banned')->default(0);
            $table->integer('speed_limit')->nullable();
            $table->integer('device_limit')->nullable();
            $table->integer('created_at')->nullable();
            $table->integer('updated_at')->nullable();
        });
        $migration = require database_path('migrations/2026_11_30_000000_create_node_api_credentials_table.php');
        $migration->up();
    }
}

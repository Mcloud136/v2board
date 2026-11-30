<?php

namespace App\Http\Controllers\V1\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\ServerV2node;
use App\Services\CapabilityService;
use App\Services\NodeApiAuthentication;
use App\Services\ServerService;
use Illuminate\Http\Request;
use ParagonIE_Sodium_Compat as SodiumCompat;
use App\Utils\Helper;

class V2nodeController extends Controller
{
    public function save(Request $request)
    {
        $params = $request->validate([
            'group_id' => 'required',
            'route_id' => 'nullable|array',
            'name' => 'required',
            'parent_id' => 'nullable|integer',
            'host' => 'required',
            'listen_ip' => 'nullable',
            'port' => 'required',
            'server_port' => 'required',
            'protocol' => 'required|in:shadowsocks,vmess,vless,trojan,tuic,hysteria2,anytls',
            'tls' => 'required|in:0,1,2',
            'tls_settings' => 'nullable|array',
            'flow' => 'nullable|in:xtls-rprx-vision',
            'network' => 'required|in:tcp,ws,grpc,http,httpupgrade,xhttp',
            'network_settings' => 'nullable|array',
            'encryption' => 'nullable',
            'encryption_settings' => 'nullable|array',
            'disable_sni' => 'required|in:0,1',
            'udp_relay_mode' => 'nullable',
            'zero_rtt_handshake' => 'required|in:0,1',
            'congestion_control' => 'nullable',
            'cipher' => 'nullable',
            'up_mbps' => 'nullable|numeric',
            'down_mbps' => 'nullable|numeric',
            'obfs' => 'nullable',
            'obfs_password' => 'nullable',
            'padding_scheme' => 'nullable',
            'tags' => 'nullable|array',
            'rate' => 'required',
            'show' => 'nullable|in:0,1',
            'sort' => 'nullable'
        ]);
        if ($params['protocol'] == 'anytls' && $params['tls'] === 0) {
            $params['tls'] = 1;
        }
        if (in_array($params['protocol'], ['hysteria2', 'trojan', 'tuic'])) {
            $params['tls'] = 1;
        }
        if (isset($params['tls']) && (int)$params['tls'] === 2) {
            $keyPair = SodiumCompat::crypto_box_keypair();
            $params['tls_settings'] = $params['tls_settings'] ?? [];
            if (!isset($params['tls_settings']['public_key'])) {
                $params['tls_settings']['public_key'] = Helper::base64EncodeUrlSafe(SodiumCompat::crypto_box_publickey($keyPair));
            }
            if (!isset($params['tls_settings']['private_key'])) {
                $params['tls_settings']['private_key'] = Helper::base64EncodeUrlSafe(SodiumCompat::crypto_box_secretkey($keyPair));
            }
            if (!isset($params['tls_settings']['short_id'])) {
                $params['tls_settings']['short_id'] = substr(sha1($params['tls_settings']['private_key']), 0, 8);
            }
            if (!isset($params['tls_settings']['server_port'])) {
                $params['tls_settings']['server_port'] = "443";
            }
        }
        if (isset($params['tls_settings']) && !empty($params['tls_settings']['ech']) && $params['tls_settings']['ech'] === 'custom') {
            if (empty($params['tls_settings']['ech_server_name'])) {
                $params['tls_settings']['ech'] = '';
            } else {
                $outerSni = $params['tls_settings']['ech_server_name'];
                if (empty($params['tls_settings']['ech_key']) || empty($params['tls_settings']['ech_config'])) {
                    $echPair = Helper::generateEchKeyPair($outerSni);
                    if (empty($params['tls_settings']['ech_key'])) {
                        $params['tls_settings']['ech_key'] = $echPair['ech_key'];
                    }
                    if (empty($params['tls_settings']['ech_config'])) {
                        $params['tls_settings']['ech_config'] = $echPair['ech_config'];
                    }
                }
            }
        }
        if (isset($params['network_settings'])) {
            $ns = $params['network_settings'];
            if (isset($ns['acceptProxyProtocol'])) {
                $ns['acceptProxyProtocol'] = filter_var($ns['acceptProxyProtocol'], FILTER_VALIDATE_BOOLEAN);
            }
            $params['network_settings'] = $ns;
        }
        if ($params['network'] != 'tcp' && isset($params['encryption']) && $params['encryption'] != 'mlkem768x25519plus') {
            $params['flow'] = null;
        }
        if ($params['network'] == 'xhttp' && isset($params['network_settings'])) {
            $ns = $params['network_settings'];
            if (isset($ns['extra']) && is_array($ns['extra'])) {
                $extra = $ns['extra'];
                if (isset($extra['xPaddingObfsMode'])) {
                    $extra['xPaddingObfsMode'] = filter_var($extra['xPaddingObfsMode'], FILTER_VALIDATE_BOOLEAN);
                }
                if (isset($extra['noGRPCHeader'])) {
                    $extra['noGRPCHeader'] = filter_var($extra['noGRPCHeader'], FILTER_VALIDATE_BOOLEAN);
                }
                if (isset($extra['noSSEHeader'])) {
                    $extra['noSSEHeader'] = filter_var($extra['noSSEHeader'], FILTER_VALIDATE_BOOLEAN);
                }
                if (isset($extra['scMaxBufferedPosts'])) {
                    $extra['scMaxBufferedPosts'] = (int)$extra['scMaxBufferedPosts'];
                }
                if (isset($extra['xmux']) && is_array($extra['xmux'])) {
                    $xmux = $extra['xmux'];
                    if (isset($xmux['hKeepAlivePeriod'])) {
                        $xmux['hKeepAlivePeriod'] = (int)$xmux['hKeepAlivePeriod'];
                    }
                    $extra['xmux'] = $xmux;
                }
                if (isset($extra['downloadSettings']) && is_array($extra['downloadSettings'])) {
                    $downloadSettings = $extra['downloadSettings'];
                    if (isset($downloadSettings['port'])) {
                        $downloadSettings['port'] = (int)$downloadSettings['port'];
                    }
                    $extra['downloadSettings'] = $downloadSettings;
                }
                $ns['extra'] = $extra;
            }
            $params['network_settings'] = $ns;
        }
        if (isset($params['encryption']) && $params['encryption'] == 'mlkem768x25519plus') {
            $keyPair = SodiumCompat::crypto_box_keypair();
            $params['encryption_settings'] = $params['encryption_settings'] ?? [];
            if (!isset($params['encryption_settings']['mode'])) {
                $params['encryption_settings']['mode'] = 'native';
            }
            if (isset($params['encryption_settings']['rtt'])) {
                if ($params['encryption_settings']['rtt'] == '1rtt') {
                    $params['encryption_settings']['ticket'] = '0s';
                }
            } else {
                $params['encryption_settings']['rtt'] = '0rtt';
                $params['encryption_settings']['ticket'] = '600s';
            }
            if (!isset($params['encryption_settings']['private_key'])) {
                $params['encryption_settings']['private_key'] = Helper::base64EncodeUrlSafe(SodiumCompat::crypto_box_secretkey($keyPair));
            }
            if (!isset($params['encryption_settings']['password'])) {
                $params['encryption_settings']['password'] = Helper::base64EncodeUrlSafe(SodiumCompat::crypto_box_publickey($keyPair));
            }
        }

        if (isset($params['padding_scheme'])) {
            $params['padding_scheme'] = json_decode($params['padding_scheme']);
        }

        if (!isset($params['up_mbps'])) {
            $params['up_mbps'] = 0;
        }
        if (!isset($params['down_mbps'])) {
            $params['down_mbps'] = 0;
        }

        if(isset($params['obfs'])) {
            if(!isset($params['obfs_password']))  $params['obfs_password'] = Helper::getServerKey($request->input('created_at'), 16);
        } else {
            $params['obfs_password'] = null;
        }

        if($params['protocol'] == 'shadowsocks' && !isset($params['cipher'])) {
            $params['cipher'] = 'aes-128-gcm';
        }

        if ($request->input('id')) {
            $server = ServerV2node::find($request->input('id'));
            if (!$server) {
                abort(500, '服务器不存在');
            }
            $owner = CapabilityService::canonicalNode($server);
            $ownerSettings = CapabilityService::saveSettings($server, $params['network_settings'] ?? []);
            if (!$owner->save()) abort(500, '保存失败');
            if ($owner->id === $server->id) {
                $params['network_settings'] = $ownerSettings;
            } else {
                unset($params['network_settings']['capability']);
            }
            try {
                $server->update($params);
            } catch (\Exception $e) {
                abort(500, '保存失败');
            }
            ServerService::flushServersCache('v2node');
            return response(['data' => true]);
        }

        $params['network_settings'] = CapabilityService::applyToSettings(
            $params['network_settings'] ?? [],
            CapabilityService::defaults()
        );
        if (!ServerV2node::create($params)) {
            abort(500, '创建失败');
        }
        ServerService::flushServersCache('v2node');
        return response([
            'data' => true
        ]);
    }

    public function capability(Request $request)
    {
        $server = ServerV2node::findOrFail($request->input('server_id'));
        if ($request->isMethod('POST')) {
            $data = $request->validate([
                'action' => 'required|in:update,rotate,revoke',
                'mode' => 'nullable|in:off,optional,required',
                'header' => 'nullable|string|max:128',
                'max_ttl_sec' => 'nullable|integer|min:1|max:3600',
                'clock_skew_sec' => 'nullable|integer|min:0|max:3600',
            ]);
            $owner = CapabilityService::canonicalNode($server);
            switch ($data['action']) {
                case 'rotate':
                    CapabilityService::rotate($owner);
                    break;
                case 'revoke':
                    CapabilityService::revoke($owner);
                    break;
                default:
                    $settings = $owner->network_settings ?? [];
                    $capability = array_merge($settings['capability'] ?? CapabilityService::defaults(), $request->only([
                        'mode', 'header', 'max_ttl_sec', 'clock_skew_sec',
                    ]));
                    $settings['capability'] = CapabilityService::normalize($capability);
                    $owner->network_settings = $settings;
            }
            $owner->save();
            ServerService::flushServersCache('v2node');
        }
        $owner = CapabilityService::canonicalNode($server);
        return response()->json(['data' => CapabilityService::masked(
            CapabilityService::capabilityForNode($owner)
        )])->header('Cache-Control', 'no-store');
    }

    public function credential(Request $request)
    {
        $data = $request->validate([
            'server_id' => 'required|integer',
            'action' => 'required|in:create,rotate,revoke',
        ]);
        $server = ServerV2node::findOrFail($data['server_id']);
        if ($data['action'] === 'revoke') {
            NodeApiAuthentication::revoke($server);
            return response()->json(['data' => ['status' => 'revoked']]);
        }
        [$credential, $token] = NodeApiAuthentication::createOrRotate($server, $data['action'] === 'rotate');
        // Plaintext is returned exactly once, at issuance/rotation only.
        return response()->json(['data' => [
            'id' => $credential->id,
            'node_type' => 'v2node',
            'node_id' => $server->id,
            'status' => $credential->status,
            'token' => $token,
            'token_masked' => '********',
            'created_at' => $credential->created_at,
            'rotated_at' => $credential->rotated_at,
            'revoked_at' => $credential->revoked_at,
        ]])->header('Cache-Control', 'no-store');
    }

    public function drop(Request $request)
    {
        if (!$request->input('id')) abort(500, '参数错误');
        if ($request->input('id')) {
            $server = ServerV2node::find($request->input('id'));
            if (!$server) {
                abort(500, '节点ID不存在');
            }
        }
        NodeApiAuthentication::revoke($server);
        $deleted = $server->delete();
        ServerService::flushServersCache('v2node');
        return response([
            'data' => $deleted
        ]);
    }

    public function update(Request $request)
    {
        $params = $request->validate([
            'show' => 'nullable|in:0,1',
        ]);

        $server = ServerV2node::find($request->input('id'));

        if (!$server) {
            abort(500, '该服务器不存在');
        }
        try {
            $server->update($params);
        } catch (\Exception $e) {
            abort(500, '保存失败');
        }
        ServerService::flushServersCache('v2node');
        return response([
            'data' => true
        ]);
    }

    public function copy(Request $request)
    {
        $server = ServerV2node::find($request->input('id'));
        if (!$server) {
            abort(500, '服务器不存在');
        }
        $copy = $server->replicate();
        $copy->parent_id = $server->id;
        $copy->show = 0;
        $settings = $server->network_settings ?? [];
        unset($settings['capability']);
        $copy->network_settings = $settings;
        if (!$copy->save()) {
            abort(500, '复制失败');
        }
        ServerService::flushServersCache('v2node');

        return response([
            'data' => true
        ]);
    }
}

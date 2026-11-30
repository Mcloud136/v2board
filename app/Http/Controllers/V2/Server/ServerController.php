<?php

namespace App\Http\Controllers\V2\Server;

use App\Http\Controllers\Controller;
use App\Services\CapabilityService;
use App\Services\ServerService;
use Illuminate\Http\Request;
use App\Utils\Helper;
use App\Exceptions\ServerApiException;

class ServerController extends Controller
{
    private $nodeInfo;
    private $nodeId;
    private $serverService;

    public function __construct(Request $request)
    {
        // Authentication is completed by NodeApiAuth before controller construction.
        $identity = $request->attributes->get('node_api_identity');
        if (!is_array($identity) || ($identity['node_type'] ?? null) !== 'v2node') {
            throw new ServerApiException('token is error');
        }
        $this->nodeId = (int)$identity['node_id'];
        $this->serverService = new ServerService();
        $this->nodeInfo = $this->serverService->getServer($this->nodeId, 'v2node');

        if (!$this->nodeInfo) {
            throw new ServerApiException('server is not exist');
        }
    }

    // 后端获取配置
    public function config(Request $request)
    {
        $networkSettings = $this->nodeInfo->network_settings ?? [];
        $networkSettings['capability'] = CapabilityService::capabilityForNode($this->nodeInfo);
        $response = [
            'listen_ip' => $this->nodeInfo->listen_ip,
            'server_port' => $this->nodeInfo->server_port,
            'network' => $this->nodeInfo->network,
            'network_settings' => $networkSettings,
            'protocol' => $this->nodeInfo->protocol,
            'tls' => $this->nodeInfo->tls,
            'tls_settings' => $this->nodeInfo->tls_settings,
            'encryption' => $this->nodeInfo->encryption,
            'encryption_settings' => $this->nodeInfo->encryption_settings,
            'flow' => $this->nodeInfo->flow,
            'cipher' => $this->nodeInfo->cipher,
            'congestion_control' => $this->nodeInfo->congestion_control,
            'zero_rtt_handshake' => $this->nodeInfo->zero_rtt_handshake ? true : false,
            'up_mbps' => $this->nodeInfo->up_mbps,
            'down_mbps' => $this->nodeInfo->down_mbps,
            'obfs' => $this->nodeInfo->obfs,
            'obfs_password' => $this->nodeInfo->obfs_password,
            'padding_scheme' => $this->nodeInfo->padding_scheme
        ];

        // xray 的 trustedXForwardedFor 是受信头名（非 CIDR）；裸 shadowsocks 无 StreamSetting，下发会报错
        if (in_array($this->nodeInfo->protocol, ['vless', 'vmess', 'trojan', 'hysteria2', 'tuic', 'anytls'], true)) {
            $response['trusted_x_forwarded_for'] = ['X-Forwarded-For'];
        }

        if ($this->nodeInfo->cipher === '2022-blake3-aes-128-gcm') {
            $response['server_key'] = Helper::getServerKey($this->nodeInfo->created_at, 16);
        }

        if ($this->nodeInfo->cipher === '2022-blake3-aes-256-gcm') {
            $response['server_key'] = Helper::getServerKey($this->nodeInfo->created_at, 32);
        }

        if ($this->nodeInfo->up_mbps == 0 && $this->nodeInfo->down_mbps == 0) {
            $response['ignore_client_bandwidth'] = true;
        } else {
            $response['ignore_client_bandwidth'] = false;
        }

        $response['base_config'] = [
            'push_interval' => (int)config('v2board.server_push_interval', 60),
            'pull_interval' => (int)config('v2board.server_pull_interval', 60),
            'node_report_min_traffic' => (int)config('v2board.server_node_report_min_traffic', 0),
            'device_online_min_traffic' => (int)config('v2board.server_device_online_min_traffic', 0)
        ];

        if ($this->nodeInfo['route_id']) {
            $response['routes'] = $this->serverService->getRoutes($this->nodeInfo['route_id']);
        }

        $rsp = json_encode($response);
        $eTag = sha1($rsp);

        // 不使用 abort(304)，避免异常路径
        if ($request->header('If-None-Match') === $eTag) {
            return response('', 304)->header('ETag', "\"{$eTag}\"")->header('Cache-Control', 'no-store');
        }

        return response($response)->header('ETag', "\"{$eTag}\"")->header('Cache-Control', 'no-store');
    }
}

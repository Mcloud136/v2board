<?php

namespace App\Http\Controllers\V1\Client;

use App\Http\Controllers\Controller;
use App\Protocols\General;
use App\Protocols\Singbox\Singbox;
use App\Protocols\Singbox\SingboxOld;
use App\Protocols\ClashMeta;
use App\Services\ServerService;
use App\Services\UserService;
use App\Utils\Helper;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    /**
     * sing-box 版本分流决策：>= 1.12.0 用新生成器，否则用旧生成器
     * 版本号必须用 version_compare 比较：字符串比较会把 1.9.0 误判为 >= 1.12.0
     */
    public static function resolveSingboxClass(?string $version): string
    {
        if (!is_null($version) && version_compare($version, '1.12.0', '>=')) {
            return Singbox::class;
        }
        return SingboxOld::class;
    }

    public function subscribe(Request $request)
    {
        $flag = $request->input('flag')
            ?? $request->header('user-agent', '');
        $flag = strtolower($flag);
        $user = $request->user;
        $userAgent = strtolower($request->header('user-agent', ''));
        $privateCapability = $request->header('X-Mcloud-Client') === config('v2board.capability_private_client_value', 'McloudClient')
            || strcasecmp((string)$request->header('X-Mclash-Client'), 'MClash') === 0
            || str_starts_with($userAgent, 'mclash/');
        if ($privateCapability && !str_contains($flag, 'sing')) {
            $flag = 'meta';
        }
        // account not expired and is not banned.
        $userService = new UserService();
        if ($userService->isAvailable($user)) {
            $serverService = new ServerService();
            $servers = $serverService->getAvailableServers($user, $privateCapability);
            if($flag) {
                if (!strpos($flag, 'sing')) {
                    $this->setSubscribeInfoToServers($servers, $user);
                    foreach (array_reverse(glob(app_path('Protocols') . '/*.php')) as $file) {
                        $file = 'App\\Protocols\\' . basename($file, '.php');
                        $class = new $file($user, $servers, ['include_capability' => $privateCapability]);
                        if (strpos($flag, $class->flag) !== false) {
                            return $class->handle();
                        }
                    }
                }
                if (strpos($flag, 'sing') !== false) {
                    $version = null;
                    if (preg_match('/sing-box\s+([0-9.]+)/i', $flag, $matches)) {
                        $version = $matches[1];
                    }
                    $class = self::resolveSingboxClass($version);
                    return (new $class($user, $servers))->handle();
                }
            }
            $class = new General($user, $servers);
            return $class->handle();
        }
    }

    private function setSubscribeInfoToServers(&$servers, $user)
    {
        if (!isset($servers[0])) return;
        if (!(int)config('v2board.show_info_to_server_enable', 0)) return;
        $useTraffic = $user['u'] + $user['d'];
        $totalTraffic = $user['transfer_enable'];
        $remainingTraffic = Helper::trafficConvert($totalTraffic - $useTraffic);
        $expiredDate = $user['expired_at'] ? date('Y-m-d', $user['expired_at']) : '长期有效';
        $userService = new UserService();
        $resetDay = $userService->getResetDay($user);
        array_unshift($servers, array_merge($servers[0], [
            'name' => "套餐到期：{$expiredDate}",
        ]));
        if ($resetDay) {
            array_unshift($servers, array_merge($servers[0], [
                'name' => "距离下次重置剩余：{$resetDay} 天",
            ]));
        }
        array_unshift($servers, array_merge($servers[0], [
            'name' => "剩余流量：{$remainingTraffic}",
        ]));
    }
}

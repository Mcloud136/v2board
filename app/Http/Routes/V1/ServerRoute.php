<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

class ServerRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'server',
            'middleware' => 'node.api'
        ], function ($router) {
            $router->any('/{class}/{action}', function($class, $action) {
                // 类白名单 + 仅允许控制器自身声明的方法，收窄反射调用面
                // 白名单比较大小写不敏感：节点端（v2node 等）历史上以 UniProxy 等大写开头形式调用，必须兼容
                $controllers = [
                    'uniproxy' => \App\Http\Controllers\V1\Server\UniProxyController::class,
                    'deepbwork' => \App\Http\Controllers\V1\Server\DeepbworkController::class,
                    'shadowsockstidalab' => \App\Http\Controllers\V1\Server\ShadowsocksTidalabController::class,
                    'trojantidalab' => \App\Http\Controllers\V1\Server\TrojanTidalabController::class,
                ];
                $controllerClass = $controllers[strtolower($class)] ?? null;
                if ($controllerClass === null || !method_exists($controllerClass, $action)) {
                    abort(404);
                }
                $reflection = new \ReflectionMethod($controllerClass, $action);
                if ($reflection->getDeclaringClass()->getName() !== $controllerClass) {
                    abort(404);
                }
                $ctrl = \App::make($controllerClass);
                return \App::call([$ctrl, $action]);
            });
        });
    }
}

<?php
declare(strict_types=1);

namespace wise\notification\RequestState;

use think\App;
use wise\notification\CodeManager;
use wise\notification\NotificationManager;
use wise\support\contracts\RequestStateResetterInterface;

/**
 * wise-notification 请求级状态重置器
 *
 * 由 wise-support 的 RequestStateRegistry 在请求边界统一调度：
 *  - Swoole 协程：宿主在每个请求开始前执行；
 *  - FPM / 非协程常驻：HttpEnd 事件兜底执行。
 *
 * 清理范围：
 *  - 容器内的 Request 级实例：NotificationManager / CodeManager。NotificationManager
 *    持有驱动实例（含 HTTP 客户端）与流式状态（channel/sync/priority/template/delay），
 *    删除容器实例后下一请求重新构建，避免长驻 worker 跨请求串扰与连接共享；
 *  - 清理前复位旧实例的流式状态；
 *  - 不清理 worker 级静态注册表（extend()/extendMiddleware()）与配置。
 */
final class NotificationStateResetter implements RequestStateResetterInterface
{
    public function resetRequestState(): void
    {
        if (!function_exists('app')) {
            return;
        }

        try {
            $container = app();
        } catch (\Throwable) {
            return;
        }

        if (!$container instanceof App) {
            return;
        }

        try {
            if ($container->exists(NotificationManager::class)) {
                $manager = $container->make(NotificationManager::class);
                if ($manager instanceof NotificationManager) {
                    $manager->resetFluentState();
                }
            }
        } catch (\Throwable) {
        }

        foreach ([
            NotificationManager::class,
            'wise.notification.manager',
            CodeManager::class,
            'wise.notification.code',
        ] as $abstract) {
            try {
                $container->delete($abstract);
            } catch (\Throwable) {
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace wise\notification\channel;

use think\facade\Cache;
use wise\support\lock\DistributedLock;

/**
 * AccessTokenCache — 第三方 access_token 共享缓存
 *
 * 企业微信 / 微信公众号等通道需要 access_token：本类提供「共享缓存 +
 * 并发刷新保护 + 失败降级」：
 * - 共享缓存：token 写入 Cache（生产建议 redis），所有进程共用同一 token；
 * - 并发保护：复用 wise-support {@see DistributedLock}，同一缓存键只放行一个刷新请求，
 *   其余进程等锁后 double-check 复用结果；
 * - 失败降级：缓存或锁不可用时直接请求平台接口，保证可用性（不因缓存故障阻断发送）。
 */
final class AccessTokenCache
{
    /** 缓存提前过期秒数，避免边界过期导致实际调用失败 */
    private const EXPIRY_SKEW_SECONDS = 300;

    /**
     * 读取或刷新 access_token
     *
     * @param string   $cacheKey 缓存键（需包含 appid / corpid 以保证隔离）
     * @param callable $refresh  刷新回调，返回 ['token' => string, 'expires_in' => int]
     * @return string access_token
     * @throws \RuntimeException 平台接口返回失败时抛出
     */
    public static function remember(string $cacheKey, callable $refresh): string
    {
        $cached = self::get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $refreshState = (object) ['error' => null];

        $refreshOnce = function () use ($cacheKey, $refresh, $refreshState): string {
            $again = self::get($cacheKey);
            if ($again !== null) {
                return $again;
            }

            try {
                $result = (array) $refresh();
            } catch (\Throwable $e) {
                $refreshState->error = $e;
                throw $e;
            }

            $token  = (string) ($result['token'] ?? '');
            if ($token === '') {
                throw new \RuntimeException('access_token 获取失败：平台返回为空');
            }

            self::set($cacheKey, $token, (int) ($result['expires_in'] ?? 7200));

            return $token;
        };

        $lock = self::createLock();
        if ($lock !== null) {
            try {
                $outcome = $lock->withLock($cacheKey . ':lock', 10, $refreshOnce, 0);

                if (!empty($outcome['acquired'])) {
                    $result = $outcome['result'] ?? null;
                    if (is_string($result) && $result !== '') {
                        return $result;
                    }
                    throw new \RuntimeException('access_token 获取失败：平台返回为空');
                }
            } catch (\Throwable $e) {
                if ($refreshState->error instanceof \Throwable) {
                    throw $refreshState->error;
                }
                error_log('[wise-notification] token 刷新锁不可用，改为轮询缓存: ' . $e->getMessage());
            }
        }

        for ($i = 0; $i < 10; $i++) {
            \wise\support\runtime\Runtime::sleep(0.15);

            $again = self::get($cacheKey);
            if ($again !== null) {
                return $again;
            }
        }

        return $refreshOnce();
    }

    /**
     * 根据缓存配置选择刷新锁驱动
     *
     * - 缓存里配置了可用的 redis store：用 redis 锁（与共享 token 缓存一致）；
     * - 否则（File 等缓存）：用 wise-support 文件锁，避免每次取 token 都在 Redis
     *   锁上等待超时；
     * - 无可用锁实现时返回 null，直接走刷新/轮询缓存降级。
     */
    private static function createLock(): ?DistributedLock
    {
        if (!class_exists(DistributedLock::class)) {
            return null;
        }

        try {
            $redisConfigured = (bool) config('cache.stores.redis');
            $redisAvailable  = extension_loaded('redis') || class_exists('\Predis\Client');

            if ($redisConfigured && $redisAvailable) {
                return new DistributedLock('redis');
            }

            if (function_exists('runtime_path')) {
                return new DistributedLock('file', ['lock_dir' => runtime_path() . 'lock']);
            }
        } catch (\Throwable) {
        }

        return null;
    }

    /**
     * 读取缓存中的 token（缓存不可用时返回 null）
     */
    private static function get(string $key): ?string
    {
        try {
            $value = Cache::get($key);
        } catch (\Throwable) {
            return null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * 写入 token（缓存不可用时静默跳过）
     */
    private static function set(string $key, string $token, int $expiresIn): void
    {
        try {
            Cache::set($key, $token, max(60, $expiresIn - self::EXPIRY_SKEW_SECONDS));
        } catch (\Throwable $e) {
            error_log('[wise-notification] access_token 写入缓存失败: ' . $e->getMessage());
        }
    }
}

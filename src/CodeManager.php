<?php

declare(strict_types=1);

namespace wise\notification;

use think\facade\Cache;
use wise\notification\contract\BatchSendResult;
use wise\notification\contract\Message;
use wise\notification\contract\Notifiable;
use wise\notification\contract\SendResult;

/**
 * CodeManager — 验证码管理器（短信 / 邮件通用）
 *
 * 职责边界：本类只负责"码"——生成、缓存、校验、发送频控；**投递**委托给
 * {@see NotificationManager}（本类不感知具体渠道实现）。
 *
 * 缓存键（前缀固定，便于排查与清理）
 * ==============================
 *   wise:notify:code:{scene}:{target}     验证码明文（TTL = code.ttl）
 *   wise:notify:code_try:{scene}:{target} 失败次数（TTL = code.ttl）
 *   wise:notify:code_cd:{scene}:{target}  重发冷却     （TTL = code.cooldown）
 *   wise:notify:code_day:{scene}:{target}:{Ymd} 当日发送计数（TTL = 当日剩余秒）
 *
 * 安全要点
 * ======
 *   - 校验使用 `hash_equals()`，避免时序侧信道；
 *   - 校验成功后**立即消费**（删除），杜绝同一验证码重放；
 *   - 失败次数超限即作废验证码，防止暴力枚举；
 *   - 冷却与每日上限用于抵御短信轰炸。
 */
class CodeManager
{
    /** 短信场景标识 */
    public const SCENE_SMS = 'sms';

    /** 邮件场景标识 */
    public const SCENE_EMAIL = 'email';

    /** 默认策略（可被 config('wise-notification.code') 覆盖） */
    protected const DEFAULTS = [
        'length'       => 6,
        'ttl'          => 300,
        'cooldown'     => 60,
        'max_per_day'  => 10,
        'max_attempts' => 5,
        'template'     => '【{site}】您的验证码是 {code}，{minutes} 分钟内有效，请勿泄露给他人。',
    ];

    public function __construct(
        protected readonly \think\App $app,
    ) {
    }

    /**
     * 生成并缓存验证码（不负责投递），返回明文验证码
     *
     * 调用方若需投递，应使用 {@see self::send()}；仅在"自行投递"的定制场景下
     * 才单独调用本方法。本方法保留生成 + 频控记账语义；`send()` 使用原子预占
     * 流程，避免先查后写的并发窗口。
     */
    public function generate(string $scene, string $target): string
    {
        $code = $this->writeCode($scene, $target);

        $this->startCooldown($scene, $target);
        $this->incrementDay($scene, $target);

        return $code;
    }

    /**
     * 写入验证码并清空失败计数
     */
    protected function writeCode(string $scene, string $target): string
    {
        $length = max(4, min(8, (int) $this->option('length')));
        $code   = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= (string) random_int(0, 9);
        }

        $ttl = max(1, (int) $this->option('ttl'));

        Cache::set($this->codeKey($scene, $target), $code, $ttl);
        Cache::delete($this->attemptKey($scene, $target));

        return $code;
    }

    /**
     * 写入重发冷却标记（cooldown <= 0 表示不启用冷却）
     */
    protected function startCooldown(string $scene, string $target): void
    {
        $cooldown = max(0, (int) $this->option('cooldown'));
        $key      = $this->cooldownKey($scene, $target);

        if ($cooldown > 0) {
            Cache::set($key, time(), $cooldown);
        } else {
            Cache::delete($key);
        }
    }

    /**
     * 当日发送计数 +1（首次创建时补当日剩余 TTL）
     */
    protected function incrementDay(string $scene, string $target): int
    {
        $dayKey   = $this->dayKey($scene, $target);
        $dayCount = (int) Cache::inc($dayKey);

        if ($dayCount < 1) {
            $dayCount = (int) Cache::get($dayKey, 0) + 1;
            Cache::set($dayKey, $dayCount, $this->secondsUntilTomorrow());
        } elseif ($dayCount === 1) {
            Cache::set($dayKey, 1, $this->secondsUntilTomorrow());
        }

        return $dayCount;
    }

    /**
     * 当日发送计数 -1（失败回滚只减 1，不能删除整天计数）
     */
    protected function decrementDay(string $scene, string $target): void
    {
        $dayKey   = $this->dayKey($scene, $target);
        $dayCount = (int) Cache::get($dayKey, 0);

        if ($dayCount <= 1) {
            Cache::delete($dayKey);
            return;
        }

        $dayKeyValue = $dayCount - 1;
        $store       = Cache::store(null);
        if (method_exists($store, 'dec')) {
            $dayKeyValue = (int) $store->dec($dayKey);
        }

        if ($dayKeyValue <= 0) {
            Cache::delete($dayKey);
        } else {
            Cache::set($dayKey, $dayKeyValue, $this->secondsUntilTomorrow());
        }
    }

    /**
     * 校验验证码
     *
     * 成功即消费（删除）；失败累计次数，超限作废。
     *
     * @param string $scene  场景（sms / email / 业务自定义）
     * @param string $target 目标（手机号 / 邮箱）
     * @param string $code   用户提交的验证码
     */
    public function verify(string $scene, string $target, string $code): bool
    {
        $code = trim($code);
        if ($code === '') {
            return false;
        }

        $claimKey = $this->codeKey($scene, $target) . ':verifying';
        if (!$this->claimOnce($claimKey, 5, time())) {
            return false;
        }

        try {
            $stored = Cache::get($this->codeKey($scene, $target));

            if (!is_string($stored) || $stored === '') {
                return false;
            }

            $maxTtl     = max(1, (int) $this->option('ttl'));
            $attemptKey = $this->attemptKey($scene, $target);

            $attempts = (int) Cache::inc($attemptKey);
            if ($attempts < 1) {
                $attempts = (int) Cache::get($attemptKey, 0) + 1;
                Cache::set($attemptKey, $attempts, $maxTtl);
            } elseif ($attempts === 1) {
                Cache::set($attemptKey, 1, $maxTtl);
            }

            if ($attempts > max(1, (int) $this->option('max_attempts'))) {
                $this->forget($scene, $target);

                return false;
            }

            if (!hash_equals($stored, $code)) {
                return false;
            }

            $this->forget($scene, $target);

            return true;
        } finally {
            $this->releaseClaim($claimKey);
        }
    }

    /**
     * 原子占位（同一验证码同时只允许一个核验请求）
     *
     * 默认缓存驱动提供原生 SET NX EX（ext-redis 的 \Redis）时走原子路径；
     * 其余驱动（File 等）退化为 has + set —— ThinkPHP 8 没有 Cache::add()，
     * 不能调用不存在的方法；文件驱动下仍有极小并发窗口，但已把重放概率降到可接受范围。
     *
     * @param string $key   占位键
     * @param int    $ttl   占位时长（秒），需覆盖一次核验的最长耗时
     * @param mixed  $value 占位值（默认 1；冷却键传当前时间戳）
     */
    protected function claimOnce(string $key, int $ttl, mixed $value = 1): bool
    {
        $ttl = max(1, $ttl);

        try {
            $store   = Cache::store(null);
            $handler = method_exists($store, 'handler') ? $store->handler() : null;
            if ($handler instanceof \Redis && method_exists($store, 'getCacheKey')) {
                return (bool) $handler->set($store->getCacheKey($key), $value, ['nx', 'ex' => $ttl]);
            }
        } catch (\Throwable) {
        }

        try {
            if (Cache::has($key)) {
                return false;
            }
            Cache::set($key, $value, $ttl);
            return true;
        } catch (\Throwable $e) {
            error_log('[wise-notification] 验证码占位失败: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * 释放核验占位键（与 claimOnce 使用同一存储驱动）
     */
    protected function releaseClaim(string $key): void
    {
        try {
            $store   = Cache::store(null);
            $handler = method_exists($store, 'handler') ? $store->handler() : null;
            if ($handler instanceof \Redis && method_exists($store, 'getCacheKey')) {
                $handler->del($store->getCacheKey($key));
                return;
            }
        } catch (\Throwable) {
        }

        try {
            Cache::delete($key);
        } catch (\Throwable) {
        }
    }

    /**
     * 发送频控检查
     *
     * @return array{allowed:bool, reason:string, retry_after:int}
     */
    public function canSend(string $scene, string $target): array
    {
        if (Cache::get($this->cooldownKey($scene, $target)) !== null) {
            $cooldown = (int) $this->option('cooldown');

            return [
                'allowed'     => false,
                'reason'      => "请求过于频繁，请 {$cooldown} 秒后再试",
                'retry_after' => $cooldown,
            ];
        }

        $sentToday = (int) Cache::get($this->dayKey($scene, $target), 0);
        $maxPerDay = (int) $this->option('max_per_day');

        if ($sentToday >= $maxPerDay) {
            return [
                'allowed'     => false,
                'reason'      => '今日验证码发送次数已达上限，请明日再试',
                'retry_after' => $this->secondsUntilTomorrow(),
            ];
        }

        return ['allowed' => true, 'reason' => '', 'retry_after' => 0];
    }

    /**
     * 生成 + 投递验证码
     *
     * @param string          $scene      场景（决定缓存命名与短信模板语义）
     * @param string          $target     目标（手机号 / 邮箱）
     * @param Notifiable|null $notifiable 可通知实体（通常为 Member）；为 null 时只生成不投递
     * @param string          $channel    投递通道（sms / email）
     * @return string 明文验证码（仅用于测试与日志排查，严禁返回给前端）
     * @throws \RuntimeException 频控拒绝或投递失败
     */
    public function send(string $scene, string $target, ?Notifiable $notifiable = null, string $channel = self::SCENE_SMS): string
    {
        $check = $this->canSend($scene, $target);

        if (!$check['allowed']) {
            throw new \RuntimeException($check['reason'], 429001);
        }

        $cooldown = max(0, (int) $this->option('cooldown'));
        if ($cooldown > 0
            && !$this->claimOnce($this->cooldownKey($scene, $target), $cooldown, time())
        ) {
            throw new \RuntimeException("请求过于频繁，请 {$cooldown} 秒后再试", 429001);
        }

        $maxPerDay = max(1, (int) $this->option('max_per_day'));
        $dayCount  = $this->incrementDay($scene, $target);
        if ($dayCount > $maxPerDay) {
            $this->decrementDay($scene, $target);
            if ($cooldown > 0) {
                Cache::delete($this->cooldownKey($scene, $target));
            }
            throw new \RuntimeException('今日验证码发送次数已达上限，请明日再试', 429001);
        }

        $code = $this->writeCode($scene, $target);

        if ($notifiable === null) {
            return $code;
        }

        $result = $this->app->make(NotificationManager::class)
            ->channel($channel)
            ->sync()
            ->priority(Message::PRIORITY_URGENT)
            ->send($notifiable, [
                'title'   => '验证码',
                'content' => $this->renderMessage($code),
                'code'    => $code,
            ]);

        $failed = $result instanceof BatchSendResult
            ? $result->failedCount > 0
            : !$result->success;

        if ($failed) {
            $this->release($scene, $target);

            throw new \RuntimeException(
                '验证码发送失败：' . ($result instanceof SendResult ? ($result->error ?: '渠道未正确配置') : '渠道未正确配置'),
                500003
            );
        }

        return $code;
    }

    /**
     * 释放某目标的全部验证码状态（验证码 / 失败计数 / 重发冷却 / 当日计数 -1）
     *
     * 供「自行投递」的调用方在投递失败时回滚使用：
     * generate()/send() 已扣掉冷却与当日额度，投递失败不回滚会让用户白等冷却、
     * 并持续消耗每日上限，最终表现为「验证码怎么都发不出去」。
     */
    public function release(string $scene, string $target): void
    {
        $this->forget($scene, $target);
        Cache::delete($this->cooldownKey($scene, $target));
        $this->decrementDay($scene, $target);
    }

    /**
     * 主动作废某目标的验证码与失败计数（不清理频控窗口）
     */
    public function forget(string $scene, string $target): void
    {
        Cache::delete($this->codeKey($scene, $target));
        Cache::delete($this->attemptKey($scene, $target));
    }

    /**
     * 渲染验证码文本（模板占位：{site} / {code} / {minutes}）
     *
     * {site} 取宿主应用名 app.app_name，缺省为「本站」；不依赖其它业务插件配置。
     */
    public function renderMessage(string $code): string
    {
        $template = (string) $this->option('template');
        $site     = (string) (config('app.app_name') ?: '本站');
        $minutes  = (int) ceil(max(1, (int) $this->option('ttl')) / 60);

        return str_replace(
            ['{site}', '{code}', '{minutes}'],
            [$site, $code, (string) $minutes],
            $template
        );
    }

    /**
     * 读取策略配置（config('wise-notification.code')）
     */
    protected function option(string $key): mixed
    {
        $code  = config('wise-notification.code');
        $value = is_array($code) ? ($code[$key] ?? null) : null;

        return $value ?? self::DEFAULTS[$key] ?? null;
    }

    protected function codeKey(string $scene, string $target): string
    {
        return "wise:notify:code:{$scene}:{$target}";
    }

    protected function attemptKey(string $scene, string $target): string
    {
        return "wise:notify:code_try:{$scene}:{$target}";
    }

    protected function cooldownKey(string $scene, string $target): string
    {
        return "wise:notify:code_cd:{$scene}:{$target}";
    }

    protected function dayKey(string $scene, string $target): string
    {
        return "wise:notify:code_day:{$scene}:{$target}:" . date('Ymd');
    }

    /**
     * 距离今日 24:00 的剩余秒数（用作日计数 TTL）
     */
    protected function secondsUntilTomorrow(): int
    {
        return max(1, strtotime('tomorrow') - time());
    }
}

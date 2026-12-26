<?php

declare(strict_types=1);

namespace wise\notification\tests;

use PHPUnit\Framework\TestCase;
use wise\notification\CodeManager;
use wise\notification\NotificationManager;
use wise\notification\RequestState\NotificationStateResetter;
use wise\notification\channel\SmsChannel;
use wise\notification\channel\WebhookChannel;
use wise\notification\contract\BatchSendResult;
use wise\notification\contract\Message;
use wise\notification\contract\Notifiable;
use wise\notification\contract\SendResult;
use wise\notification\job\SendNotificationJob;
use wise\notification\middleware\NotificationMiddleware;
use wise\notification\middleware\PreferenceCheckMiddleware;
use wise\notification\middleware\SendContext;
use wise\notification\model\NotificationAuditLog;
use wise\notification\model\NotificationHistory;
use wise\notification\model\NotificationTemplate;
use wise\notification\preference\PreferenceManager;
use wise\notification\security\DataMasker;
use wise\notification\tests\helpers\TestJob as Job;
use wise\notification\tests\helpers\TestQueueFacade as QueueFacade;
use wise\notification\throttle\ThrottleManager;

/**
 * 发布前审核回归测试
 */
class ReleaseAuditRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        wise_notification_test_reset();
    }

    private function notifiable(string $id = '1', string $type = 'user', bool $wants = true): Notifiable
    {
        return new class($id, $type, $wants) implements Notifiable {
            public function __construct(
                private string $id,
                private string $type,
                private bool $wants,
            ) {}

            public function routeNotificationFor(string $channel): string|array
            {
                return $this->id;
            }

            public function wantsNotification(string $channel, ?string $type = null): bool
            {
                return $this->wants;
            }

            public function quietHours(): ?array
            {
                return null;
            }

            public function maxDailyNotifications(string $channel): ?int
            {
                return null;
            }

            public function getNotifiableId(): string
            {
                return $this->id;
            }

            public function getNotifiableType(): string
            {
                return $this->type;
            }
        };
    }


    /** @test */
    public function code_manager_generate_and_verify_consumes_code_without_redis(): void
    {
        $manager = new CodeManager(app());
        $code    = $manager->generate('sms', '13800138000');

        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertTrue($manager->verify('sms', '13800138000', $code));
        $this->assertFalse($manager->verify('sms', '13800138000', $code));
    }

    /** @test */
    public function code_manager_rejects_after_max_attempts_and_invalidates(): void
    {
        $manager = new CodeManager(app());
        $code    = $manager->generate('email', 'user@example.com');

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($manager->verify('email', 'user@example.com', '000000'));
        }
        $this->assertFalse($manager->verify('email', 'user@example.com', $code));
    }

    /** @test */
    public function code_manager_send_reserves_cooldown_and_release_rolls_back_once(): void
    {
        $manager = new CodeManager(app());

        $code = $manager->send('sms', '13900139000');
        $this->assertNotEmpty($code);

        try {
            $manager->send('sms', '13900139000');
            $this->fail('冷却期内应拒绝重发');
        } catch (\RuntimeException $e) {
            $this->assertSame(429001, $e->getCode());
        }

        $manager->release('sms', '13900139000');
        $this->assertNotEmpty($manager->send('sms', '13900139000'));
    }

    /** @test */
    public function code_manager_release_decrements_daily_count_instead_of_wiping(): void
    {
        $manager = new CodeManager(app());
        $manager->generate('sms', '13700137000');
        $manager->generate('sms', '13700137000');
        $dayKey = 'wise:notify:code_day:sms:13700137000:' . date('Ymd');
        $this->assertSame(2, (int) \think\facade\Cache::get($dayKey, 0));

        $manager->release('sms', '13700137000');
        $this->assertSame(1, (int) \think\facade\Cache::get($dayKey, 0));
    }


    /** @test */
    public function sms_channel_template_params_exclude_title_content_and_internal_keys(): void
    {
        $channel = new SmsChannel();
        $message = new Message('验证码', '您的验证码是 123456', [
            'title'         => '验证码',
            'content'       => '您的验证码是 123456',
            'code'          => '123456',
            'type'          => 'verify_code',
            'message_type'  => 'verify_code',
            'template_code' => 'SMS_1',
            'alt_body'      => 'alt',
            'from'          => ['address' => 'a@b.com'],
            '_priority'     => 'urgent',
        ]);

        $method = new \ReflectionMethod(SmsChannel::class, 'templateParams');
        $method->setAccessible(true);
        $params = $method->invoke($channel, $message);

        $this->assertSame(['code' => '123456'], $params);
    }


    /** @test */
    public function throttle_window_is_per_channel_user_not_message_type(): void
    {
        $throttle = new ThrottleManager();
        $target   = $this->notifiable('win-user');

        for ($i = 0; $i < 10; $i++) {
            $r = $throttle->shouldThrottle($target, 'email', 'type_' . $i, false, false);
            $this->assertFalse($r['throttled'], "第 {$i} 次应在窗口内");
        }

        $blocked = $throttle->shouldThrottle($target, 'email', 'another_type', false, false);
        $this->assertTrue($blocked['throttled']);
        $this->assertStringContainsString('rate_limit', $blocked['reason']);

        $probe = \wise\support\rate\RateLimiter::for(10, 30)
            ->withPrefix(ThrottleManager::PREFIX_WINDOW)
            ->by('email:user:win-user')
            ->via('redis');
        $this->assertSame(10, $probe->attempts());
    }

    /** @test */
    public function preference_middleware_resolves_type_and_marks_block_non_retryable(): void
    {
        $this->assertSame('verify_code', PreferenceManager::resolveMessageType(
            new Message('t', 'c', ['type' => 'verify_code'])
        ));
        $this->assertSame('security', PreferenceManager::resolveMessageType(
            new Message('t', 'c', ['message_type' => 'security', 'type' => 'verify_code'])
        ));
        $this->assertSame('general', PreferenceManager::resolveMessageType(new Message('t', 'c')));

        $middleware = new PreferenceCheckMiddleware();
        $result = $middleware->handle(
            new SendContext('email', $this->notifiable('blocked-user', 'user', false), new Message('t', 'c')),
            fn (SendContext $ctx): SendResult => new SendResult(true, $ctx->channel)
        );

        $this->assertFalse($result->success);
        $this->assertFalse($result->retryable);
        $this->assertSame(SendResult::STATUS_BLOCKED, $result->status);
    }

    /** @test */
    public function failed_send_refunds_throttle_window_and_daily_quota(): void
    {
        $manager = new NotificationManager(app());
        $manager->extend('email', new class implements \wise\notification\channel\ChannelDriver {
            public function send(Notifiable $notifiable, Message $message): SendResult
            {
                return new SendResult(false, 'email', error: 'gateway error');
            }
            public function getName(): string
            {
                return 'email';
            }
        });

        $target = $this->notifiable('refund-user');
        $result = $manager->dispatch('email', $target, new Message('t', 'c', ['type' => 'system']));
        $this->assertFalse($result->success);

        $window = \wise\support\rate\RateLimiter::for(10, 30)
            ->withPrefix(ThrottleManager::PREFIX_WINDOW)
            ->by('email:user:refund-user')
            ->via('redis');
        $this->assertSame(0, $window->attempts(), '发送失败应返还窗口计数');

        $daily = \wise\support\rate\RateLimiter::for(20, 86400)
            ->withPrefix(ThrottleManager::PREFIX_DAILY)
            ->by('email:user:refund-user:' . date('Ymd'))
            ->via('redis');
        $this->assertSame(0, $daily->attempts(), '发送失败应返还日配额计数');
    }


    /** @test */
    public function data_masker_masks_all_pii_types_in_same_text(): void
    {
        $masker = new DataMasker();
        $masked = $masker->maskString('phone 13812345678 mail zhangsan@example.com');

        $this->assertStringNotContainsString('13812345678', $masked);
        $this->assertStringNotContainsString('zhangsan@example.com', $masked);
        $this->assertStringContainsString('138****5678', $masked);
        $this->assertStringContainsString('z***@example.com', $masked);
    }

    /** @test */
    public function history_sanitize_redacts_verification_code_in_content(): void
    {
        $payload = NotificationHistory::encodePayload([
            'title'   => '验证码',
            'content' => '【本站】您的验证码是 483920，5 分钟内有效',
            'data'    => ['code' => '483920', 'phone' => '13812345678'],
        ]);

        $out = NotificationHistory::sanitize([
            'message_payload' => $payload,
            'response'        => 'send to 13812345678 / a@b.com failed',
            'error'           => 'mail a@b.com phone 13812345678',
        ]);

        $this->assertStringNotContainsString('483920', (string) $out['message_payload']);
        $this->assertStringNotContainsString('13812345678', (string) $out['message_payload']);
        $this->assertStringNotContainsString('13812345678', (string) $out['response']);
        $this->assertStringNotContainsString('a@b.com', (string) $out['response']);
        $this->assertStringNotContainsString('a@b.com', (string) $out['error']);
    }

    /** @test */
    public function audit_log_masks_error_pii(): void
    {
        $record = NotificationAuditLog::log([
            'action'          => 'retry',
            'channel'         => 'email',
            'notifiable_type' => 'user',
            'notifiable_id'   => '1',
            'status'          => 'failed',
            'error'           => 'mail a@b.com phone 13812345678 failed',
        ]);

        $error = (string) $record->getAttr('error');
        $this->assertStringNotContainsString('a@b.com', $error);
        $this->assertStringNotContainsString('13812345678', $error);
    }


    /** @test */
    public function job_does_not_retry_blocked_result(): void
    {
        (new NotificationManager(app()))->extendMiddleware(new class implements NotificationMiddleware {
            public function handle(SendContext $context, callable $next): SendResult
            {
                return new SendResult(
                    success: false,
                    channel: $context->channel,
                    error: 'Blocked by policy',
                    status: SendResult::STATUS_BLOCKED,
                    retryable: false,
                );
            }
        });

        $job = new Job();
        (new SendNotificationJob())->fire($job, [
            'channel'         => 'email',
            'notifiable_type' => AuditJobNotifiable::class,
            'notifiable_id'   => '1',
            'message'         => ['title' => 'T', 'content' => 'C', 'data' => ['type' => 'system']],
            'message_type'    => 'direct',
            'retry'           => ['attempt' => 0, 'max_attempts' => 5, 'backoff' => [1]],
        ]);

        $this->assertTrue($job->isDeleted());
        $this->assertSame(0, QueueFacade::getPushedCount(SendNotificationJob::class), '策略拦截不应重新入队重试');
    }

    /** @test */
    public function job_retries_transport_failure(): void
    {
        (new NotificationManager(app()))->extendMiddleware(new class implements NotificationMiddleware {
            public function handle(SendContext $context, callable $next): SendResult
            {
                return new SendResult(false, $context->channel, error: 'gateway 500');
            }
        });

        $job = new Job();
        (new SendNotificationJob())->fire($job, [
            'channel'         => 'email',
            'notifiable_type' => AuditJobNotifiable::class,
            'notifiable_id'   => '1',
            'message'         => ['title' => 'T', 'content' => 'C', 'data' => []],
            'message_type'    => 'direct',
            'retry'           => ['attempt' => 0, 'max_attempts' => 5, 'backoff' => [1]],
        ]);

        $this->assertTrue($job->isDeleted());
        $this->assertSame(1, QueueFacade::getPushedCount(SendNotificationJob::class), '传输失败应延迟重试');
    }


    /** @test */
    public function job_success_updates_history_to_sent_without_retry(): void
    {
        (new NotificationManager(app()))->extend('email', new class implements \wise\notification\channel\ChannelDriver {
            public function send(Notifiable $notifiable, Message $message): SendResult
            {
                return new SendResult(true, 'email', response: 'OK', status: SendResult::STATUS_SENT);
            }
            public function getName(): string
            {
                return 'email';
            }
        });

        $history = NotificationHistory::record([
            'channel'         => 'email',
            'notifiable_type' => AuditJobNotifiable::class,
            'notifiable_id'   => '1',
            'message_type'    => 'direct',
            'message_payload' => NotificationHistory::encodePayload(['title' => 'T', 'content' => 'C', 'data' => []]),
            'status'          => 'pending',
            'create_time'     => date('Y-m-d H:i:s'),
        ]);

        $job = new Job();
        (new SendNotificationJob())->fire($job, [
            'channel'         => 'email',
            'notifiable_type' => AuditJobNotifiable::class,
            'notifiable_id'   => '1',
            'message'         => ['title' => 'T', 'content' => 'C', 'data' => []],
            'message_type'    => 'direct',
            'history_id'      => $history->getKey(),
            'retry'           => ['attempt' => 0, 'max_attempts' => 5, 'backoff' => [1]],
        ]);

        $this->assertTrue($job->isDeleted());
        $this->assertSame(0, QueueFacade::getPushedCount(SendNotificationJob::class));
        $this->assertSame('sent', (string) NotificationHistory::find($history->getKey())?->getAttr('status'));
    }

    /** @test */
    public function state_resetter_removes_request_scoped_manager_instance(): void
    {
        $container = app();
        $manager   = new NotificationManager($container);
        $manager->channel('sms')->sync()->priority(Message::PRIORITY_URGENT)->template('welcome');
        $container->instance(NotificationManager::class, $manager);

        (new NotificationStateResetter())->resetRequestState();

        $this->assertFalse($container->exists(NotificationManager::class));
    }


    /** @test */
    public function access_token_cache_does_not_retry_after_refresh_exception(): void
    {
        $calls = 0;

        try {
            \wise\notification\channel\AccessTokenCache::remember('test:token:key', function () use (&$calls): array {
                $calls++;
                throw new \RuntimeException('platform down');
            });
            $this->fail('平台刷新异常应原样上抛');
        } catch (\RuntimeException $e) {
            $this->assertSame('platform down', $e->getMessage());
        }

        $this->assertSame(1, $calls, '刷新回调失败不应在轮询后被二次调用');
    }

    /** @test */
    public function access_token_cache_caches_successful_refresh(): void
    {
        $calls = 0;
        $refresh = function () use (&$calls): array {
            $calls++;
            return ['token' => 'tok-123', 'expires_in' => 7200];
        };

        $first  = \wise\notification\channel\AccessTokenCache::remember('test:token:ok', $refresh);
        $second = \wise\notification\channel\AccessTokenCache::remember('test:token:ok', $refresh);

        $this->assertSame('tok-123', $first);
        $this->assertSame('tok-123', $second);
        $this->assertSame(1, $calls);
    }


    /** @test */
    public function batch_send_result_get_sent_includes_sync_success(): void
    {
        $result = BatchSendResult::fromResults([
            new SendResult(true, 'email', response: 'ok'),
            new SendResult(true, 'queue', status: SendResult::STATUS_QUEUED),
            new SendResult(false, 'sms', error: 'fail'),
        ]);

        $this->assertCount(1, $result->getSent());
        $this->assertCount(1, $result->getQueued());
    }

    /** @test */
    public function message_get_supports_dotted_path_and_templates_prefer_channel(): void
    {
        $message = new Message('t', 'c', ['from' => ['address' => 'a@b.com', 'name' => 'A']]);
        $this->assertSame('a@b.com', $message->get('from.address'));
        $this->assertNull($message->get('from.missing'));

        NotificationTemplate::create([
            'code' => 'multi', 'name' => 'email', 'channel' => 'email', 'locale' => 'zh_CN',
            'title' => 'email title', 'content' => 'email content', 'status' => 1,
        ]);
        NotificationTemplate::create([
            'code' => 'multi', 'name' => 'sms', 'channel' => 'sms', 'locale' => 'zh_CN',
            'title' => 'sms title', 'content' => 'sms content', 'status' => 1,
        ]);

        $sms = NotificationTemplate::getByCode('multi', 'zh_CN', 'sms');
        $this->assertNotNull($sms);
        $this->assertSame('sms title', $sms->getAttr('title'));

        $fallback = NotificationTemplate::getByCode('multi', 'zh_CN', 'webhook');
        $this->assertNotNull($fallback);
    }

    /** @test */
    public function webhook_rejects_private_endpoints_and_excludes_internal_keys_from_body(): void
    {
        $channel = new WebhookChannel();
        $method  = new \ReflectionMethod(WebhookChannel::class, 'assertEndpointAllowed');
        $method->setAccessible(true);

        foreach (['http://127.0.0.1/x', 'file:///etc/passwd', 'http://[::1]/x', 'http://169.254.169.254/'] as $url) {
            try {
                $method->invoke($channel, $url);
                $this->fail("应拒绝端点: {$url}");
            } catch (\RuntimeException) {
                $this->assertTrue(true);
            }
        }

        $resolve = $method->invoke($channel, 'https://8.8.8.8/hook');
        $this->assertSame(['8.8.8.8:443:8.8.8.8'], $resolve);

        $buildBody = new \ReflectionMethod(WebhookChannel::class, 'buildBody');
        $buildBody->setAccessible(true);
        $body = $buildBody->invoke($channel, [], new Message('t', 'c', [
            'success_codes'  => [0],
            'success_pattern' => '/OK/',
            'foo'            => 'bar',
        ]));
        $this->assertArrayNotHasKey('success_codes', $body);
        $this->assertArrayNotHasKey('success_pattern', $body);
        $this->assertSame('bar', $body['foo']);
    }

    /** @test */
    public function template_compiler_escapes_array_values_when_html_escape_enabled(): void
    {
        $compiler = new \wise\notification\template\TemplateCompiler();
        $rendered = $compiler->render('{v}', ['v' => ['html' => '<script>alert(1)</script>']]);

        $this->assertStringNotContainsString('<script>', $rendered);
    }

    /** @test */
    public function dispatch_unknown_channel_returns_non_retryable_failure(): void
    {
        $manager = new NotificationManager(app());
        $result  = $manager->dispatch('channel_not_registered', $this->notifiable('u1'), new Message('t', 'c'));

        $this->assertFalse($result->success);
        $this->assertFalse($result->retryable);
        $this->assertStringContainsString('未注册的通知通道驱动', (string) $result->error);
    }
}

/**
 * 队列任务回归测试用 Notifiable（带静态 find 入口）
 */
class AuditJobNotifiable implements Notifiable
{
    use \wise\notification\traits\NotifiableTrait;

    public function routeNotificationFor(string $channel): string|array
    {
        return '1';
    }

    public static function find($id): ?self
    {
        return $id ? new self() : null;
    }

    public function getNotifiableId(): string
    {
        return '1';
    }

    public function getNotifiableType(): string
    {
        return 'user';
    }
}

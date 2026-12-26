<?php

declare(strict_types=1);

namespace wise\notification\health;

use wise\notification\NotificationManager;
use wise\support\tools\HttpClient;

/**
 * ChannelHealthCheck — 通道连通性健康检查
 *
 * 心跳检测各通道是否可用，支持：
 * - SMTP 连接测试
 * - HTTP API 连通性测试（钉钉/飞书/Webhook）
 * - 企业微信 access_token 获取测试
 * - 微信公众号 access_token 获取测试
 */
class ChannelHealthCheck
{
    /**
     * 检查所有通道健康状态
     *
     * @return array<string, array{healthy: bool, latency_ms: int, error: string}>
     */
    public function checkAll(): array
    {
        $channels = ['email', 'sms', 'dingtalk', 'wecom', 'feishu', 'webhook', 'wechat_oa', 'database'];
        $results = [];

        foreach ($channels as $channel) {
            $results[$channel] = $this->check($channel);
        }

        return $results;
    }

    /**
     * 检查单个通道
     */
    public function check(string $channel): array
    {
        $config = config("wise-notification.channels.{$channel}", []);
        $startTime = microtime(true);

        try {
            $healthy = match ($channel) {
                'email'    => $this->checkEmail($config),
                'sms'      => $this->checkSms($config),
                'dingtalk' => $this->checkHttpEndpoint(
                    $config['webhook_url'] ?? '',
                    'dingtalk'
                ),
                'wecom'    => $this->checkWecom($config),
                'feishu'   => $this->checkHttpEndpoint(
                    $config['webhook_url'] ?? '',
                    'feishu'
                ),
                'webhook'  => $this->checkHttpEndpoint(
                    $config['endpoint'] ?? '',
                    'webhook'
                ),
                'wechat_oa' => $this->checkWechatOa($config),
                'database'  => true,
                default    => $this->checkCustomChannel($channel),
            };

            $latencyMs = (int) ((microtime(true) - $startTime) * 1000);

            return [
                'healthy'    => $healthy,
                'latency_ms' => $latencyMs,
                'error'      => $healthy ? '' : 'Channel health check failed',
            ];
        } catch (\Throwable $e) {
            return [
                'healthy'    => false,
                'latency_ms' => (int) ((microtime(true) - $startTime) * 1000),
                'error'      => $e->getMessage(),
            ];
        }
    }

    /**
     * 检查所有不健康的通道
     *
     * @return array<string, array>
     */
    public function getUnhealthyChannels(): array
    {
        $all = $this->checkAll();
        return array_filter($all, fn (array $r) => !$r['healthy']);
    }

    /**
     * 格式化健康检查报告
     */
    public function getReport(): string
    {
        $all = $this->checkAll();
        return $this->formatReport($all);
    }

    /**
     * 格式化指定检查结果集
     *
     * @param array<string, array{healthy: bool, latency_ms: int, error: string}> $all
     */
    public function formatReport(array $all): string
    {
        $lines = [];
        $lines[] = '=== 通知通道健康检查报告 ===';
        $lines[] = '检查时间: ' . date('Y-m-d H:i:s');
        $lines[] = '';

        $unhealthyCount = 0;
        foreach ($all as $channel => $result) {
            $icon = $result['healthy'] ? '[OK]' : '[FAIL]';
            $latency = $result['latency_ms'];
            $error = $result['error'] ? " — {$result['error']}" : '';
            $lines[] = "{$icon} {$channel} ({$latency}ms){$error}";

            if (!$result['healthy']) {
                $unhealthyCount++;
            }
        }

        $total = count($all);
        $lines[] = '';
        $lines[] = "结果: {$total} 个通道，{$unhealthyCount} 个异常";

        return implode("\n", $lines);
    }


    private function checkEmail(array $config): bool
    {
        $host = $config['host'] ?? '';
        $port = (int) ($config['port'] ?? 587);

        if (empty($host)) return true;

        try {
            $timeout = 5;
            $errno = 0;
            $errstr = '';
            $socket = @fsockopen(
                ($config['encryption'] ?? 'tls') === 'ssl' ? "ssl://{$host}" : $host,
                $port,
                $errno,
                $errstr,
                $timeout,
            );
            if ($socket) {
                fclose($socket);
                return true;
            }
            return false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 短信通道：校验服务商与其必填凭证
     *
     * provider=none 视为未启用（无需检查）；provider 非法或凭证缺失时
     * 发送必然失败，故判定为不健康。
     */
    private function checkSms(array $config): bool
    {
        $provider = (string) ($config['provider'] ?? 'aliyun');

        if ($provider === 'none') {
            return true;
        }
        if (!in_array($provider, ['aliyun', 'tencent'], true)) {
            return false;
        }

        $required = $provider === 'aliyun'
            ? ['access_key_id', 'access_secret', 'sign_name']
            : ['secret_id', 'secret_key', 'app_id', 'sign_name'];

        $sub = (array) ($config[$provider] ?? []);
        foreach ($required as $field) {
            if (empty($sub[$field])) {
                return false;
            }
        }

        $sdk = $provider === 'aliyun'
            ? implode('\\', ['AlibabaCloud', 'SDK', 'Dysmsapi', 'V20170525', 'Dysmsapi'])
            : implode('\\', ['TencentCloud', 'Sms', 'V20210111', 'SmsClient']);

        return class_exists($sdk);
    }

    /**
     * 端点是否允许探测（协议白名单 + 禁止内网/保留地址）
     *
     * 与 WebhookChannel 的 SSRF 防护保持一致：健康检查同样由服务端发起请求，
     * 没有这层校验时，把 endpoint 配成 127.0.0.1:6379 / 云元数据地址，
     * 就能把「测试连通性」按钮变成内网端口探测器。
     */
    private function isEndpointAllowed(string $url): bool
    {
        $parts = parse_url($url);
        if (!$parts || empty($parts['host'])) {
            return false;
        }

        if (!in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return false;
        }

        $host = trim((string) $parts['host'], '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips = [$host];
        } else {
            $ips = [];
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                $ips = array_merge($ips, $v4);
            }
            $records = @dns_get_record($host, DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (!empty($record['ipv6'])) {
                        $ips[] = (string) $record['ipv6'];
                    }
                }
            }
            $ips = array_values(array_unique($ips));
        }

        if ($ips === []) {
            return false;
        }

        foreach ($ips as $ip) {
            if (!is_string($ip) || !filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            )) {
                return false;
            }
        }

        return true;
    }

    /**
     * HTTP 端点连通性检查
     *
     * 判定：2xx / 3xx 视为连通；405（端点存在但不接受 GET，Webhook 常见）同样视为连通；
     * 其余（含 401/403/404 与 5xx）判定为异常。
     */
    private function checkHttpEndpoint(string $url, string $_label): bool
    {
        if (empty($url)) return true;

        if (!$this->isEndpointAllowed($url)) {
            return false;
        }

        try {
            $client = $this->createHttpClient();

            $response = $client->get($url, [
                'timeout'         => 10,
                'connect_timeout' => 5,
                'headers'         => ['User-Agent' => 'WiseAdmin-HealthCheck/1.0'],
            ]);
            $statusCode = $response->getStatusCode();

            return ($statusCode >= 200 && $statusCode < 400) || $statusCode === 405;
        } catch (\Throwable) {
            return false;
        }
    }

    private function checkWecom(array $config): bool
    {
        $corpId = $config['corp_id'] ?? '';
        $secret = $config['secret'] ?? '';

        if (empty($corpId) || empty($secret)) return true;

        try {
            $client = $this->createHttpClient();
            $response = $client->get(
                "https://qyapi.weixin.qq.com/cgi-bin/gettoken?corpid=" . urlencode((string) $corpId) . "&corpsecret=" . urlencode((string) $secret),
                ['timeout' => 10, 'connect_timeout' => 5],
            );
            $data = json_decode((string) $response->getBody(), true);
            return ($data['errcode'] ?? -1) === 0;
        } catch (\Throwable) {
            return false;
        }
    }

    private function checkWechatOa(array $config): bool
    {
        $appId = $config['app_id'] ?? '';
        $appSecret = $config['app_secret'] ?? '';

        if (empty($appId) || empty($appSecret)) return true;

        try {
            $client = $this->createHttpClient();
            $response = $client->get(
                "https://api.weixin.qq.com/cgi-bin/token?grant_type=client_credential&appid=" . urlencode((string) $appId) . "&secret=" . urlencode((string) $appSecret),
                ['timeout' => 10, 'connect_timeout' => 5],
            );
            $data = json_decode((string) $response->getBody(), true);
            return isset($data['access_token']);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 创建健康检查用 HttpClient：禁止跟随重定向（防 302 引向内网），关闭自动重试
     */
    private function createHttpClient(): HttpClient
    {
        return HttpClient::instance([
            'verify'          => true,
            'http_errors'     => false,
            'allow_redirects' => ['max' => 0],
            'max_retries'     => 0,
        ]);
    }

    private function checkCustomChannel(string $channel): bool
    {
        try {
            $manager = app()->make(NotificationManager::class);
            $driver = $manager->resolveDriver($channel);
            return $driver !== null;
        } catch (\Throwable) {
            return false;
        }
    }
}

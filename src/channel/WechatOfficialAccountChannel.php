<?php

declare(strict_types=1);

namespace wise\notification\channel;

use wise\notification\contract\Notifiable;
use wise\notification\contract\Message;
use wise\notification\contract\SendResult;
use wise\support\tools\HttpClient;
use wise\support\tools\HttpException;

/**
 * WechatOfficialAccountChannel — 微信公众号模板消息通道驱动
 *
 * 通过微信公众号模板消息 API 发送通知，适合 C 端用户触达。
 * 使用 appid + secret 获取 access_token，token 由 AccessTokenCache 共享缓存
 * （跨进程复用 + 分布式锁防并发刷新）。
 * 需要微信服务号并已申请模板消息权限。
 *
 * API 文档：https://developers.weixin.qq.com/doc/offiaccount/Message_Management/Template_Message.html
 */
class WechatOfficialAccountChannel implements \wise\notification\connector\NotificationConnectorInterface
{
    use \wise\notification\connector\NotificationConnectorTrait;

    private ?HttpClient $httpClient = null;

    public function getName(): string
    {
        return 'wechat_oa';
    }

    /**
     * 发送微信公众号模板消息
     */
    public function send(Notifiable $notifiable, Message $message): SendResult
    {
        $config = config('wise-notification.channels.wechat_oa', []);
        $appId = $config['app_id'] ?? '';
        $appSecret = $config['app_secret'] ?? '';
        $startTime = microtime(true);

        try {
            if (empty($appId) || empty($appSecret)) {
                throw new \RuntimeException('微信公众号发送失败：app_id/app_secret 未配置');
            }

            $toUser = $notifiable->routeNotificationFor('wechat_oa');
            if (is_array($toUser)) {
                $toUser = (string) ($toUser[0] ?? '');
            }
            if (empty($toUser)) {
                throw new \RuntimeException('微信公众号发送失败：接收者 OpenID 为空');
            }

            $accessToken = $this->getAccessToken($appId, $appSecret);

            $templateId = $message->get('template_id')
                ?: $config['default_template_id']
                ?? null;

            if (empty($templateId)) {
                throw new \RuntimeException('微信公众号发送失败：template_id 未指定');
            }

            $url = $message->get('url');
            $miniprogram = $message->get('miniprogram');

            $templateData = $message->get('template_data', []);
            if (empty($templateData)) {
                $templateData = [
                    'first'    => ['value' => $message->title, 'color' => '#173177'],
                    'keyword1' => ['value' => $message->content, 'color' => '#173177'],
                ];

                $extraFields = array_diff_key(
                    $message->data,
                    array_flip(['title', 'content', 'template_id', 'url', 'miniprogram',
                        'template_data', 'msgtype', 'at_all', 'at_mobiles', '_priority'])
                );
                $idx = 2;
                foreach ($extraFields as $value) {
                    $templateData["keyword{$idx}"] = [
                        'value' => is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE),
                        'color' => '#173177',
                    ];
                    $idx++;
                }
            }

            $body = [
                'touser'      => $toUser,
                'template_id' => $templateId,
                'data'        => $this->formatTemplateData($templateData),
            ];

            if ($url !== null) {
                $body['url'] = $url;
            }

            if ($miniprogram !== null && is_array($miniprogram)) {
                $body['miniprogram'] = [
                    'appid'    => $miniprogram['appid'] ?? '',
                    'pagepath' => $miniprogram['pagepath'] ?? '',
                ];
            }

            $response = $this->postJson(
                'https://api.weixin.qq.com/cgi-bin/message/template/send?access_token=' . urlencode($accessToken),
                $body
            );
            $durationMs = (int) ((microtime(true) - $startTime) * 1000);

            $responseData = json_decode($response, true);
            if (!is_array($responseData)) {
                $responseData = [];
            }
            $errcode = $responseData['errcode'] ?? -1;

            if ($errcode === 0) {
                return new SendResult(
                    success: true,
                    channel: 'wechat_oa',
                    response: $response,
                    durationMs: $durationMs,
                );
            }

            return new SendResult(
                success: false,
                channel: 'wechat_oa',
                response: $response,
                error: $responseData['errmsg'] ?? 'Unknown error',
                durationMs: $durationMs,
            );
        } catch (\Throwable $e) {
            $durationMs = (int) ((microtime(true) - $startTime) * 1000);
            return new SendResult(
                success: false,
                channel: 'wechat_oa',
                error: $e->getMessage(),
                durationMs: $durationMs,
            );
        }
    }

    /**
     * 获取微信公众号 access_token
     *
     * 通过 AccessTokenCache 做跨进程共享缓存 + 并发刷新保护（默认有效期 7200 秒，提前 300 秒刷新）。
     */
    private function getAccessToken(string $appId, string $appSecret): string
    {
        return AccessTokenCache::remember(
            "wise_notification:token:wechat_oa:{$appId}",
            function () use ($appId, $appSecret): array {
                $response = $this->getJson(
                    "https://api.weixin.qq.com/cgi-bin/token?grant_type=client_credential&appid=" . urlencode($appId) . "&secret=" . urlencode($appSecret)
                );
                $data = json_decode($response, true);

                if (!isset($data['access_token'])) {
                    throw new \RuntimeException(
                        '微信公众号获取 access_token 失败：' . ($data['errmsg'] ?? 'Unknown error')
                    );
                }

                return [
                    'token'      => (string) $data['access_token'],
                    'expires_in' => (int) ($data['expires_in'] ?? 86400),
                ];
            }
        );
    }

    /**
     * 格式化模板数据（添加 value + color 包装）
     */
    private function formatTemplateData(array $data): array
    {
        $formatted = [];
        foreach ($data as $key => $item) {
            if (is_string($item)) {
                $formatted[$key] = ['value' => $item, 'color' => '#173177'];
            } elseif (is_array($item) && isset($item['value'])) {
                $formatted[$key] = [
                    'value' => $item['value'],
                    'color' => $item['color'] ?? '#173177',
                ];
            }
        }
        return $formatted;
    }

    private function postJson(string $url, array $data): string
    {
        try {
            $client = $this->getHttpClient();
            $response = $client->post($url, [
                'json'             => $data,
                'timeout'          => 10,
                'connect_timeout'  => 5,
                'headers'          => ['Content-Type' => 'application/json; charset=utf-8'],
            ]);
            return (string) $response->getBody();
        } catch (HttpException $e) {
            throw new \RuntimeException('微信公众号 HTTP 请求失败：' . $e->getMessage(), 0, $e);
        }
    }

    private function getJson(string $url): string
    {
        try {
            $client = $this->getHttpClient();
            $response = $client->get($url, [
                'timeout'         => 10,
                'connect_timeout' => 5,
            ]);
            return (string) $response->getBody();
        } catch (HttpException $e) {
            throw new \RuntimeException('微信公众号 HTTP GET 请求失败：' . $e->getMessage(), 0, $e);
        }
    }

    private function getHttpClient(): HttpClient
    {
        if ($this->httpClient === null) {
            $this->httpClient = HttpClient::instance([
                'verify'          => true,
                'http_errors'     => false,
                'allow_redirects' => ['max' => 0],
                'max_retries'     => 0,
            ]);
        }
        return $this->httpClient;
    }
}

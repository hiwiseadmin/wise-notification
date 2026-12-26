# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.0.4] - 2026-12-26

### 新增
- `CodeManager::release()`：一次清理验证码、失败计数、重发冷却与当日计数，供自行投递的调用方在投递失败时回滚，避免用户没收到码却要白等冷却、当日额度还被扣掉。
- `SendResult::$retryable` 与 `SendResult::STATUS_BLOCKED`：区分不可重试的策略拦截/halt 与可重试的传输失败；历史新增 `blocked` 状态。
- 新增 `code.*` 配置、`channels.email.timeout` 默认值与 `channels.sms.tencent.region`（`TENCENT_SMS_REGION`）。

### 变更
- 移除 `guzzlehttp/guzzle`，钉钉/飞书/企微/公众号/Webhook 通道与健康检查统一改用 `wise-support\tools\HttpClient`（保留 SQL/证书校验、禁止重定向与端点解析固定）；`phpmailer/phpmailer`（`^6.11 || ^7.0`）、`topthink/think-queue`、`topthink/think-migration` 改为可选依赖。
- 队列降级：未安装 `topthink/think-queue` 时 `send()`/`batch()` 自动降级为同步发送，安装后恢复异步队列与重试链路。
- `throttle` 窗口限流改为「每用户·每通道」固定窗口；发送失败自动回滚窗口/配额计数，被拦截尝试不占额度；兼容 ThinkPHP File/Redis 驱动。
- Webhook HMAC 签名改为 `{timestamp}.{json body}` 写入 `auth.hmac_header` 请求头并附 `X-Timestamp`；响应体读取限制 1MB。
- `wise:notification:health` 不健康时返回非零退出码；`wise:notification:clean-history` 同时清理过期审计日志。

### 修复
- 短信模板参数剔除通道内部键（`title` / `content` / `type` / `message_type` / `template_code` / `alt_body` / `from`），避免被当作模板变量提交导致阿里云 / 腾讯云模板校验失败。
- 修复 `CodeManager::verify()` 在无可用 Redis 时降级调用不存在的 `Cache::add()` 导致 `TypeError`/校验恒失败的问题；修复 `canSend→generate` 并发窗口、失败回滚误删整天计数、`ttl<=0` 永久缓存、硬编码站点名称等问题。
- 修复异步队列把偏好/免打扰/配额/频控拦截与 `NotificationSending::halt()` 当作可重试失败导致的反复重试与死信。
- 修复 `DataMasker::maskString()` 首条规则命中即返回导致多类 PII 漏遮；历史 `message_payload` 正文敏感原值与审计错误同步脱敏。
- 修复 `NotificationPreference::getOrCreate()` 并发唯一冲突捕获错异常类型；`AccessTokenCache` 刷新回调异常误判为锁故障并二次请求。
- 修复模板数组值未 HTML 转义、Webhook 响应过大与 `success_codes` 透传、企业微信/公众号 token URL 未编码、Email `from.address` 点号取值不生效、`NotificationTemplate::getByCode()` 未按通道筛选、`BatchSendResult::getSent()` 对同步结果为空等问题。

## [1.0.3] - 2026-11-25

### Added
- Initial release

[1.0.3]: https://github.com/hiwiseadmin/wise-notification/releases/tag/v1.0.3

[Unreleased]: https://github.com/hiwiseadmin/wise-notification/compare/v1.0.4...HEAD
[1.0.4]: https://github.com/hiwiseadmin/wise-notification/releases/tag/v1.0.4

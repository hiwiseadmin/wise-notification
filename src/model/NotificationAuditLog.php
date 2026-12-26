<?php

declare(strict_types=1);

namespace wise\notification\model;

use think\Model;

/**
 * NotificationAuditLog — 通知审计日志模型
 *
 * 对应 notification_audit_logs 表，记录批量入队、节流拦截、重试、死信等
 * 策略事件（正常发送链路由 notification_histories 逐条记录）。
 */
class NotificationAuditLog extends Model
{
    protected $name = 'notification_audit_logs';

    /** 自动时间戳 */
    protected $autoWriteTimestamp = false;

    /** 快捷创建审计记录 */
    public static function log(array $data): self
    {
        $data['create_time'] = $data['create_time'] ?? date('Y-m-d H:i:s');

        $masker = new \wise\notification\security\DataMasker();
        if ($masker->hasRules()) {
            foreach (['error', 'context'] as $field) {
                if (isset($data[$field]) && is_string($data[$field]) && $data[$field] !== '') {
                    $data[$field] = $masker->maskString($data[$field]);
                }
            }
        }

        return static::create($data);
    }

    /** 按操作筛选 */
    public function scopeByAction($query, string $action): void
    {
        $query->where('action', '=', $action);
    }

    /** 按状态筛选 */
    public function scopeByStatus($query, string $status): void
    {
        $query->where('status', '=', $status);
    }

    /** 按时间范围筛选 */
    public function scopeInDateRange($query, string $start, string $end): void
    {
        $query->whereBetween('create_time', [$start, $end]);
    }

    /** 按通道筛选 */
    public function scopeByChannel($query, string $channel): void
    {
        $query->where('channel', '=', $channel);
    }

    /**
     * 获取指定时间段内审计日志失败占比（策略事件维度）
     */
    public static function getFailureRate(string $start, string $end, ?string $channel = null): array
    {
        $query = static::whereBetween('create_time', [$start, $end]);
        if ($channel !== null) {
            $query->where('channel', $channel);
        }

        $total = $query->count();
        $failed = (clone $query)->where('status', 'failed')->count();

        return [
            'total'       => $total,
            'failed'      => $failed,
            'success'     => $total - $failed,
            'failure_rate' => $total > 0 ? round(($failed / $total) * 100, 2) : 0,
        ];
    }
}

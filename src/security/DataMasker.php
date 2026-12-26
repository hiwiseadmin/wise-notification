<?php

declare(strict_types=1);

namespace wise\notification\security;

/**
 * DataMasker — 敏感字段脱敏器
 *
 * 对通知内容中的敏感信息（手机、邮箱、验证码、Token 等）进行脱敏处理。
 * 用于发送历史中的 message_payload / response / error。
 *
 * 两套规则（配置来源可分别覆盖）
 * ==============================
 * - `audit.mask_fields`  按**字段名**匹配（{@see mask()}，递归），
 *   包含整字段替换规则（验证码/密码/Token 等 key 命中即替换）。
 * - `audit.mask_content` 用于**自由文本**自动识别（{@see maskString()}），
 *   只放局部遮蔽模式（手机/邮箱），避免整字段替换规则把任意非空文本变成 `***`。
 *
 * 使用位置：
 * - NotificationHistory::sanitize()（落库最后一道防线，覆盖 record() 与更新路径）
 */
class DataMasker
{
    /** @var array<string, array{pattern: string, replacement: string}> 字段名规则 */
    private array $rules;

    /** @var array<string, array{pattern: string, replacement: string}> 自由文本规则 */
    private array $contentRules;

    public function __construct(?array $rules = null, ?array $contentRules = null)
    {
        $this->rules        = $rules ?? (array) config('wise-notification.audit.mask_fields', []);
        $this->contentRules = $contentRules ?? (array) config('wise-notification.audit.mask_content', []);
    }

    /**
     * 是否配置了有效脱敏规则
     */
    public function hasRules(): bool
    {
        return $this->rules !== [] || $this->contentRules !== [];
    }

    /**
     * 脱敏数组中的所有敏感字段（递归，按键名匹配）
     */
    public function mask(array $data): array
    {
        return $this->maskRecursive($data);
    }

    /**
     * 脱敏单个字符串
     *
     * 指定 $fieldType 且存在同名字段规则时按其脱敏；
     * 否则用自由文本规则做自动识别（命中第一条产生变化的规则即返回）。
     */
    public function maskString(string $value, string $fieldType = 'default'): string
    {
        if (isset($this->rules[$fieldType]['pattern'])) {
            return $this->apply($value, $this->rules[$fieldType]);
        }

        foreach ($this->contentRules as $rule) {
            if (!is_array($rule) || !isset($rule['pattern'], $rule['replacement'])) {
                continue;
            }
            $value = $this->apply($value, $rule);
        }

        return $value;
    }

    /**
     * 收集数据中命中字段脱敏规则的原始标量值
     *
     * 用于把正文/标题里出现的验证码、Token 等原值一并替换掉（例如
     * CodeManager 的验证码正文含明文 6 位码，而 data.code 已被遮成 ***）。
     *
     * @return string[]
     */
    public function collectSensitiveValues(mixed $data): array
    {
        $values = [];

        if (is_array($data)) {
            foreach ($data as $key => $value) {
                if (is_string($key) && isset($this->rules[$key]['pattern']) && is_scalar($value)) {
                    $string = (string) $value;
                    if ($string !== '') {
                        $values[] = $string;
                    }
                    continue;
                }
                foreach ($this->collectSensitiveValues($value) as $nested) {
                    $values[] = $nested;
                }
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * 替换文本中出现的敏感原值（长值优先，避免短值先替换破坏长值）
     *
     * @param string   $value
     * @param string[] $sensitiveValues
     */
    public function redactValues(string $value, array $sensitiveValues): string
    {
        $values = array_filter(
            array_map('strval', $sensitiveValues),
            static fn (string $v): bool => $v !== '' && strlen($v) >= 4
        );
        usort($values, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($values as $sensitive) {
            $value = str_replace($sensitive, '***', $value);
        }

        return $value;
    }

    /**
     * 添加自定义字段脱敏规则
     */
    public function addRule(string $field, string $pattern, string $replacement): void
    {
        $this->rules[$field] = ['pattern' => $pattern, 'replacement' => $replacement];
    }


    /**
     * 执行单条规则；非法正则（preg_replace 返回 null）时保留原值
     */
    private function apply(string $value, array $rule): string
    {
        if (!isset($rule['pattern'], $rule['replacement'])) {
            return $value;
        }

        $result = @preg_replace((string) $rule['pattern'], (string) $rule['replacement'], $value);

        return $result ?? $value;
    }

    private function maskRecursive(mixed $data): mixed
    {
        if (is_array($data)) {
            $result = [];
            foreach ($data as $key => $value) {
                if (is_string($key) && isset($this->rules[$key]['pattern']) && is_scalar($value)) {
                    $result[$key] = $this->apply((string) $value, $this->rules[$key]);
                } else {
                    $result[$key] = $this->maskRecursive($value);
                }
            }
            return $result;
        }

        return $data;
    }
}

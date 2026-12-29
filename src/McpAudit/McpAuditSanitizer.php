<?php

declare(strict_types=1);

namespace ChiefGroup\LaravelShare\McpAudit;

use Stringable;

/**
 * MCP 审计摘要脱敏器：递归隐藏/掩码 + 截断，默认按保守口径处理敏感字段。
 *
 * 可通过 config('qf_share.mcp_audit.hide_fields' / 'mask_fields') 覆盖字段名单，
 * 或在应用里调用 McpAuditLogger::sanitizeUsing() 注入自定义净化器。
 */
final class McpAuditSanitizer
{
    private const DEFAULT_MAX_CHARS = 2000;

    public const DEFAULT_HIDE_FIELDS = [
        'password', 'passwd', 'pwd', 'token', 'access_token', 'refresh_token', 'secret',
        'signature', 'ossaccesskeyid', 'expires', 'security-token',
        'x-oss-signature', 'x-oss-credential', 'x-oss-date', 'x-oss-security-token',
        'id_card', 'identity_no', 'payment_account', 'full_address', 'address', 'detail',
        'remark', 'note', 'notes',
    ];

    public const DEFAULT_MASK_FIELDS = [
        'mobile', 'phone', 'tel', 'account', 'email',
        'name', 'member_name', 'customer_name', 'contact_name', 'real_name',
    ];

    private readonly int $maxChars;

    private readonly int $maxItems;

    private readonly int $maxDepth;

    /** @var array<int, string> */
    private readonly array $hideFields;

    /** @var array<int, string> */
    private readonly array $maskFields;

    /**
     * @param  array<int, string>  $hideFields
     * @param  array<int, string>  $maskFields
     */
    public function __construct(
        int $maxChars = self::DEFAULT_MAX_CHARS,
        int $maxItems = 50,
        int $maxDepth = 6,
        array $hideFields = self::DEFAULT_HIDE_FIELDS,
        array $maskFields = self::DEFAULT_MASK_FIELDS,
    ) {
        $this->maxChars   = $maxChars > 0 ? $maxChars : self::DEFAULT_MAX_CHARS;
        $this->maxItems   = max(1, $maxItems);
        $this->maxDepth   = max(1, $maxDepth);
        $this->hideFields = self::lowered($hideFields);
        $this->maskFields = self::lowered($maskFields);
    }

    /**
     * 递归净化任意参数值。
     */
    public function value(mixed $value, ?string $field = null, int $depth = 0): mixed
    {
        if ($field !== null && in_array(strtolower($field), $this->hideFields, true)) {
            return '[hidden]';
        }

        if (is_array($value)) {
            return $this->items($value, $depth);
        }

        if (is_object($value)) {
            return $value instanceof Stringable ? $this->text((string) $value) : $value::class;
        }

        if ($field !== null && in_array(strtolower($field), $this->maskFields, true) && $value !== null) {
            return $this->partial((string) $value);
        }

        return is_string($value) ? $this->text($value) : $value;
    }

    /**
     * 长文本截断，保留原始长度便于判断是否被裁过。
     */
    public function text(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $length = mb_strlen($value);

        return $length <= $this->maxChars
            ? $value
            : mb_substr($value, 0, $this->maxChars) . "…[截断，原长 {$length} 字符]";
    }

    /**
     * 部分掩码：手机号留前 3 后 4，邮箱留本地首字符与域名，其他只留首字符。
     */
    public function partial(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        if (preg_match('/\A\d{7,15}\z/D', $value) === 1) {
            return substr($value, 0, 3) . '****' . substr($value, -4);
        }

        if (str_contains($value, '@') && filter_var($value, FILTER_VALIDATE_EMAIL) !== false) {
            [$local, $domain] = explode('@', $value, 2);

            return mb_substr($local, 0, 1) . str_repeat('*', max(1, mb_strlen($local) - 1)) . '@' . $domain;
        }

        return mb_substr($value, 0, 1) . str_repeat('*', min(max(1, mb_strlen($value) - 1), 8));
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     */
    private function items(array $items, int $depth): array
    {
        if ($depth >= $this->maxDepth) {
            return ['_note' => 'max-depth'];
        }

        $safe    = [];
        $counted = 0;

        foreach ($items as $key => $item) {
            if ($counted++ >= $this->maxItems) {
                $safe['_truncated_items'] = count($items) - $this->maxItems;

                break;
            }

            $safe[$key] = $this->value($item, is_string($key) ? $key : null, $depth + 1);
        }

        return $safe;
    }

    /**
     * @param  array<int, string>  $list
     * @return array<int, string>
     */
    private static function lowered(array $list): array
    {
        return array_values(array_map(static fn ($item): string => strtolower((string) $item), $list));
    }
}

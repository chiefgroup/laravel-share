<?php

declare(strict_types=1);

namespace ChiefGroup\LaravelShare\McpWrite;

/**
 * 写操作开关（fail-closed）
 *
 * 总开关关闭时一律拒绝；开启后默认允许所有写工具，仅拒绝 disabled_tools
 * 中列出的工具（"*" 表示全部禁用；留空表示不限制）。users/tenants 等
 * 可选限制按需在应用配置中追加，默认不限制。调用方用 allows() 在写工具执行前统一判断。
 *
 * 配置读取 qf_share.mcp_write（默认由包配置读取 MCP_WRITE_ENABLED / MCP_WRITE_DISABLED_TOOLS）。
 */
final class WriteGate
{
    /**
     * @param  string  $tool  对外工具名（camelCase）
     * @param  string|int|null  $operatorId  调用人 ID，STDIO 调试可为空
     * @param  string|null  $tenantId  租户编号，平台工具可为空
     */
    public function allows(string $tool, string|int|null $operatorId = null, ?string $tenantId = null): bool
    {
        if (! (bool) config('qf_share.mcp_write.enabled', false)) {
            return false;
        }

        $disabledTools = (array) config('qf_share.mcp_write.disabled_tools', []);
        if (in_array('*', $disabledTools, true) || in_array($tool, $disabledTools, true)) {
            return false;
        }

        $users = array_map('strval', (array) config('qf_share.mcp_write.users', []));
        if ($users !== [] && ! in_array((string) ($operatorId ?? ''), $users, true)) {
            return false;
        }

        $tenants = (array) config('qf_share.mcp_write.tenants', []);
        if ($tenants !== [] && ($tenantId === null || ! in_array($tenantId, $tenants, true))) {
            return false;
        }

        return true;
    }
}

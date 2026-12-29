<?php

return [
    'node' => [
        'host' => env('QF_SHARE_JSON_NODE_HOST', '127.0.0.1'),
        // jsonrpc（历史 TCP 端口，兼容旧配置；当前服务统一走 jsonrpc-http）
        'port' => env('QF_SHARE_JSON_NODE_PORT', 9503),
        // jsonrpc-http（当前 MCP 审计及 laravel-share 服务使用）
        'port_http' => env('QF_SHARE_JSON_NODE_PORT_HTTP', 9504),
    ],
    // RPC 超时（秒）：timeout 为单次请求超时，connect_timeout 为连接超时；留空表示 Guzzle 默认（不限制）
    'timeout' => env('QF_SHARE_RPC_TIMEOUT'),
    'connect_timeout' => env('QF_SHARE_RPC_CONNECT_TIMEOUT'),

    // MCP 读写操作审计（McpAuditLogger / AuditsToolCalls 使用）
    'mcp_audit' => [
        // 工具调用审计开关（读、写工具统一经 AuditingCallTool 记录）
        'enabled' => filter_var(env('MCP_AUDIT_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        // 项目标识（审计与写幂等共用）：1=飞雀 2=宠小皮
        'project' => (int) env('MCP_AUDIT_PROJECT', 1),
        // 如需覆盖默认脱敏/截断参数，可在应用配置中追加 max_chars / max_items / max_depth / hide_fields / mask_fields，
        // 或调用 McpAuditLogger::sanitizeUsing() 注入自定义净化器
    ],

    // MCP 写操作治理（写开关/禁用名单；限流与幂等使用代码默认值，特殊需求可在应用配置中覆盖；幂等数据统一在 qf-share group 库）
    'mcp_write' => [
        // 写操作默认关闭，fail-closed；开启后默认允许所有写工具
        'enabled' => filter_var(env('MCP_WRITE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // 禁用的写工具名单（逗号分隔；留空=不限制，"*" 表示全部禁用）
        'disabled_tools' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('MCP_WRITE_DISABLED_TOOLS', '')),
        ))),
    ],
];

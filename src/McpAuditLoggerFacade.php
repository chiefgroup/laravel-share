<?php

namespace ChiefGroup\LaravelShare;

use ChiefGroup\LaravelShare\McpAudit\McpAuditLogger;
use Illuminate\Support\Facades\Facade;

/**
 * MCP 读写操作审计日志 Facade（经 qf-share JSON-RPC 写入）
 *
 * @method static int|null record(array $attributes)
 * @method static McpAuditLogger sanitizeUsing(callable $sanitizer)
 */
class McpAuditLoggerFacade extends Facade
{
    /**
     * @return string
     */
    protected static function getFacadeAccessor()
    {
        return McpAuditLogger::class;
    }
}

<?php

declare(strict_types=1);

namespace ChiefGroup\LaravelShare\McpAudit;

use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * laravel/mcp Server 审计接入（一行接入）：
 *   class PetServer extends Server { use \ChiefGroup\LaravelShare\McpAudit\AuditsToolCalls; }
 *
 * - 把 tools/call 换成带统一审计钩子的 AuditingCallTool（读、写工具统一记录）；
 * - 在消息处理前记住 initialize / _meta 中的 MCP 客户端信息，供后续 tools/call 解析。
 */
trait AuditsToolCalls
{
    protected function boot(): void
    {
        parent::boot();

        $this->addMethod('tools/call', AuditingCallTool::class);
    }

    protected function runMethodHandle(JsonRpcRequest $request, ServerContext $context): iterable|JsonRpcResponse
    {
        McpClientContext::remember($request);

        return parent::runMethodHandle($request, $context);
    }
}

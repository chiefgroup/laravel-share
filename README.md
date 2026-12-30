# laravel-share

1. 在 config/app.php 注册 ServiceProvider 和 Facade (Laravel 5.5 + 无需手动注册)

```
'providers' => [
    // ...
    ChiefGroup\LaravelShare\ServiceProvider::class,
],
'aliases' => [
    // ...
    'WsService' => ChiefGroup\LaravelShare\WsServiceFacade::class,
],
```

2. 创建配置文件：php artisan vendor:publish --provider="ChiefGroup\LaravelShare\ServiceProvider"
3. 修改应用根目录下的 config/qf_share.php 中对应的参数即可。

## MCP 共享治理接入

完整接入步骤、职责边界、配置项与验收清单见 [docs/mcp-integration.md](docs/mcp-integration.md)。核心流程：

1. 发布/同步 `config/qf_share.php`，按项目设置 `QF_SHARE_JSON_NODE_HOST`、`QF_SHARE_JSON_NODE_PORT_HTTP`；`project` 自动取调用项目 `config('app.name')`（`APP_NAME`），`MCP_AUDIT_ENABLED` 有默认值，需要时再配。
2. Server 一行接入（读、写工具调用统一自动审计，无需在工具里手工落库）：

```php
use ChiefGroup\LaravelShare\McpAudit\AuditsToolCalls;

class PetServer extends Server
{
    use AuditsToolCalls;
}
```

3. 写工具只需声明业务元数据（可选接口 `ProvidesAuditMetadata`），成功响应会自动回填本次调用的 `audit_id`：

```php
use ChiefGroup\LaravelShare\McpAudit\ProvidesAuditMetadata;

class StoreMemberFeedbackProcess extends Tool implements ProvidesAuditMetadata
{
    public function auditMetadata(array $arguments): array
    {
        return [
            'action' => 'process_store_member_feedback',
            'target_type' => 'store_member_feedback',
            'target_id' => is_numeric($arguments['feedback_id'] ?? null) ? (string) (int) $arguments['feedback_id'] : null,
        ];
    }
}
```

`status` / `error_code` 从工具结果信封自动推导（`pending` 映射待核对），`idempotency_key` 从入参自动提取；`operator_*`、`tenant_id`、`ip`、`user_agent`、`mcp_client`、`project` 自动从当前请求/登录态/配置补全，`params`/`result` 自动脱敏；如项目已有自己的脱敏器，可调用 `app(McpAuditLogger::class)->sanitizeUsing(fn ($value) => $yourSanitizer->value($value))` 覆盖。

## MCP 写操作治理（开关/禁用名单 / 限流 / 幂等）

包内 `ChiefGroup\LaravelShare\McpWrite` 提供统一实现（关键配置只有 `MCP_WRITE_ENABLED` 和 `MCP_WRITE_DISABLED_TOOLS`；其余使用代码默认值）：

- `WriteGate`：写开关与禁用名单（默认关闭 fail-closed；开启后默认允许所有写工具，仅排除禁用名单）
- `ToolRateLimiter`：按「工具 + 调用人」限流（默认 10 次/60 秒）
- `IdempotencyStore` + `IdempotencyDecision` + `IdempotencyRecord`：经 qf-share `McpIdempotencyService` RPC 统一读写 group 库幂等表（默认 TTL 86400 秒 / processing 超时 300 秒；project 自动取调用项目 `config('app.name')`）
- `mcp:prune-idempotency` 命令及每日 03:10 调度随包自动加载（仅安装了 `laravel/mcp` 的项目生效），内部调用 qf-share RPC 统一清理过期记录；幂等表迁移在 qf-share 仓库

使用：

```php
use ChiefGroup\LaravelShare\McpWrite\IdempotencyStore;
use ChiefGroup\LaravelShare\McpWrite\ToolRateLimiter;
use ChiefGroup\LaravelShare\McpWrite\WriteGate;

if (! app(WriteGate::class)->allows($toolName, $operatorId, $tenantId)) {
    return ToolError::response('write_disabled', $traceId);
}
$decision = app(IdempotencyStore::class)->begin($toolName, $operatorKey, $idempotencyKey, $params);
// ...限流、上游调用、状态迁移
```

关键配置环境变量：`MCP_WRITE_ENABLED`（默认 false）、`MCP_WRITE_DISABLED_TOOLS`（逗号分隔；留空不限制，`*` 全部禁用）。限流/幂等/用户租户限制等特殊配置可在应用配置或运行期覆盖 `qf_share.mcp_write.*`（如 `rate_limit.tools.{tool}`、`idempotency.ttl`、`users`、`tenants`）。

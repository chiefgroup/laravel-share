# MCP 共享治理接入指南

面向所有基于 `laravel/mcp` 的 MCP 项目：接入 `chiefgroup/laravel-share` 后，读/写工具审计、写开关与禁用名单、工具级限流、幂等（经 qf-share RPC 统一管理）、清理命令都由包统一提供，业务项目只写工具本身。

## 1. 职责边界

| 能力 | 归属 | 项目需要做什么 |
|---|---|---|
| `tools/call` 读写统一审计 | `laravel-share` | Server 加一行 `use AuditsToolCalls;` |
| 审计字段补全（operator/tenant/ip/UA/clientInfo/project）与脱敏 | `laravel-share` | 可选：注入项目自定义脱敏器 |
| 写工具业务元数据（action/target_type/target_id） | MCP 项目 | 写工具实现 `ProvidesAuditMetadata` |
| 写开关与禁用工具名单 | `laravel-share` | 只配 `MCP_WRITE_ENABLED` / `MCP_WRITE_DISABLED_TOOLS` |
| 工具级限流 | `laravel-share` | 使用默认值，特殊需求再按工具覆盖 |
| 幂等状态机（processing/succeeded/failed/pending） | `laravel-share` + qf-share | 写工具调用 `IdempotencyStore`（内部 RPC） |
| 幂等表 `mcp_idempotency_keys` 与迁移 | `qf-share` group 库 | 部署 qf-share 时执行迁移；MCP 项目无需建表 |
| `mcp:prune-idempotency` 命令与每日 03:10 调度 | `laravel-share` | 无需写代码；命令通过 RPC 清理过期记录 |
| 业务接口、权限点、业务错误码、响应信封、参数校验 | MCP 项目 | 按项目自身规范实现 |
| 认证、租户解析、数据范围、上游 API 客户端 | MCP 项目 | 按项目自身规范实现 |

> 包内 `McpServiceProvider` 只有在项目安装了 `laravel/mcp`（存在 `Laravel\Mcp\Server`）时才会加载迁移、注册清理命令和调度，非 MCP 业务应用共用 `laravel-share` 不会被影响。

## 2. 安装与配置

### 2.1 安装依赖

```bash
composer require chiefgroup/laravel-share:dev-master
```

包自动发现两个服务提供者：

- `ChiefGroup\LaravelShare\ServiceProvider`（qf-share RPC）
- `ChiefGroup\LaravelShare\McpServiceProvider`（MCP 审计/写治理默认配置、迁移、清理命令与调度）

### 2.2 配置 qf-share RPC

项目 `config/qf_share.php` 只需配置 qf-share 节点（`mcp_audit`、`mcp_write` 由包默认配置提供，无需在项目里重复写）：

```php
return [
    'node' => [
        'host' => env('QF_SHARE_JSON_NODE_HOST', '127.0.0.1'),
        // 历史 JSON-RPC TCP 端口（兼容旧配置；当前服务走 port_http）
        'port' => (int) env('QF_SHARE_JSON_NODE_PORT', 9503),
        'port_http' => (int) env('QF_SHARE_JSON_NODE_PORT_HTTP', 9504),
    ],
    'timeout' => (int) env('QF_SHARE_RPC_TIMEOUT', 10),
    'connect_timeout' => (int) env('QF_SHARE_RPC_CONNECT_TIMEOUT', 3),
];
```

### 2.3 关键环境变量

项目里只需要配置关键项：

| 变量 | 默认 | 说明 |
|---|---|---|
| `QF_SHARE_JSON_NODE_HOST` | `127.0.0.1` | qf-share JSON-RPC 节点 |
| `QF_SHARE_JSON_NODE_PORT_HTTP` | `9504` | qf-share jsonrpc-http 端口（MCP 审计使用） |
| `QF_SHARE_JSON_NODE_PORT` | `9503` | 历史 JSON-RPC TCP 端口（兼容旧配置；一般无需配置） |
| `MCP_AUDIT_PROJECT` | `1` | 可选：1=飞雀，2=宠小皮（审计与幂等共用） |
| `MCP_WRITE_ENABLED` | `false` | 写操作总开关（fail-closed） |
| `MCP_WRITE_DISABLED_TOOLS` | 空 | 可选：禁用写工具名单（逗号分隔；留空不限制，`*` 全部禁用） |

其余均有代码默认值，常规无需配置：审计开关 `MCP_AUDIT_ENABLED=true`、RPC 超时 10/3 秒、限流 10 次/60 秒、幂等 TTL 86400 秒、processing 超时 300 秒、调用人/租户限制留空。特殊需求可在应用配置或运行期覆盖 `qf_share.mcp_audit.*` / `qf_share.mcp_write.*`（如按工具覆盖 `rate_limit.tools.{tool}`、`idempotency.ttl`、`users`、`tenants`）。

### 2.4 建表

审计表 `mcp_audit_logs` 与幂等表 `mcp_idempotency_keys` 都在 qf-share group 库（带 `project` 字段），迁移由 qf-share 仓库维护，部署 qf-share 时执行：

```bash
php bin/hyperf.php migrate
```

MCP 项目无需再为幂等表执行本地迁移。

## 3. 接入审计钩子（必做，一行代码）

在需要审计的 MCP Server 上 `use` 包内 trait：

```php
use ChiefGroup\LaravelShare\McpAudit\AuditsToolCalls;
use Laravel\Mcp\Server;

class PetServer extends Server
{
    use AuditsToolCalls;
}
```

接入后所有 `tools/call` 自动生效，不需要在工具里写任何审计代码：

- 读、写工具统一记录；重放、校验失败、限流、超时 pending 等调用都会记录
- `action` 默认 `read`（写工具由 `ProvidesAuditMetadata` 声明）
- `status` / `error_code` 从响应信封自动推导（`pending` → `pending`，其余错误 → `failed`）
- `idempotency_key` 从入参自动提取
- 写工具成功响应自动回填本次调用的 `data.audit_id`（重放也会回填本次新审计 id）
- `user_agent` 取请求 `User-Agent`；`mcp_client` 从 `_meta['io.modelcontextprotocol/clientInfo']` 与 initialize 的 `clientInfo` 解析并缓存，缺失退回 User-Agent
- `project` 取 `config('qf_share.mcp_audit.project')`（`MCP_AUDIT_PROJECT`）
- `params` / `result` 自动脱敏、截断后经 qf-share RPC 写入 `mcp_audit_logs`；写入失败只记 error 日志，不阻断业务
- `trace_id` 优先取当前请求属性 `trace_id` / 请求头 `X-Trace-Id`，缺失自动生成

不要在工具或 Server 中再手工调用 `McpAuditLogger` 记录 `tools/call`，否则同一次调用会重复落两条审计。

### 3.1 可选：使用项目自己的脱敏器

默认用包内 `McpAuditSanitizer`；项目已有出网日志脱敏配置时，可注入覆盖：

```php
use ChiefGroup\LaravelShare\McpAudit\McpAuditLogger;

$this->app->afterResolving(McpAuditLogger::class, function (McpAuditLogger $logger): void {
    // 示例：复用项目已有的出网日志脱敏器
    $logger->sanitizeUsing(fn (mixed $value): mixed => app(YourLogSanitizer::class)->value($value));
});
```

也可在应用配置中追加 `qf_share.mcp_audit.max_chars` / `max_items` / `max_depth` / `hide_fields` / `mask_fields` 覆盖默认值。

## 4. 接入写工具

### 4.1 声明业务元数据

写工具实现 `ProvidesAuditMetadata`，只返回业务元数据（不要做审计落库）：

```php
use ChiefGroup\LaravelShare\McpAudit\ProvidesAuditMetadata;

class StoreMemberFeedbackProcess extends Tool implements ProvidesAuditMetadata
{
    public function auditMetadata(array $arguments): array
    {
        $feedbackId = $arguments['feedback_id'] ?? null;

        return [
            'action'      => 'process_store_member_feedback',
            'target_type' => 'store_member_feedback',
            'target_id'   => is_numeric($feedbackId) && (int) $feedbackId > 0 ? (string) (int) $feedbackId : null,
        ];
    }
}
```

### 4.2 使用包内写治理组件

```php
use ChiefGroup\LaravelShare\McpWrite\IdempotencyStore;
use ChiefGroup\LaravelShare\McpWrite\ToolRateLimiter;
use ChiefGroup\LaravelShare\McpWrite\WriteGate;
```

固定流水线：

1. `app(WriteGate::class)->allows($this->name, $operatorId, $tenantId)`：总开关关闭或工具在禁用名单中时返回 `write_disabled`
2. 参数校验：必填 `idempotency_key`（8-64 位）与 `reason`（不参与幂等哈希）
3. `$store->begin($tool, $operatorKey, $idempotencyKey, $params)`：
   - `replay`：直接返回缓存结果摘要（`meta.replayed=true`）
   - `pending`：返回 `pending`，不自动重试
   - `conflict`：返回 `idempotency_conflict`
   - `inProgress`：返回 `conflict`
4. `app(ToolRateLimiter::class)->attempt($tool, $operatorKey)`，超限先 `fail()` 幂等记录再返回 `rate_limited`
5. 调用上游写接口；明确失败 `fail()`，超时/结果未知 `markPending()`，成功 `succeed($record, $summary)`
6. 返回成功响应（`data.status=succeeded`、`idempotency_key`、`change`）；`audit_id` / `status` / `error_code` 由统一审计钩子自动处理

> 幂等状态经 qf-share RPC 统一存储；qf-share 幂等服务不可用时 `begin()` 抛出异常，写工具必须 fail-closed 返回 `internal_error`，不得继续调用上游写接口。`McpIdempotencyService::search` 可按 `project`、工具、调用人、幂等键、状态查询，供后台统一排查。

`operatorKey` 必须用 `IdempotencyStore::operatorKey()` 生成：平台 `admin:{user_id}`、租户 `store:{tenant_id}:{user_id}`。

状态迁移返回 `false` 表示记录已被其他请求接管或清理，记录告警但不得重试上游。完整示例参考 `feique-mcp` 的 `app/Mcp/Tools/StoreMemberFeedbackProcess.php`。

## 5. 可选：在项目里手动使用 McpAuditLogger

非 `tools/call` 场景（如后台任务、业务事件审计）可直接使用：

```php
use ChiefGroup\LaravelShare\McpAudit\McpAuditLogger;

$id = app(McpAuditLogger::class)->record([
    'tool' => 'custom-job',
    'action' => 'sync',
    'status' => McpAuditLogger::STATUS_SUCCESS,
    'params' => ['tenant_id' => 1],
]);
```

## 6. 接入验收清单

- [ ] `composer update` 后 `php artisan about` / 包发现无报错，`McpServiceProvider` 已加载
- [ ] qf-share 审计表 `mcp_audit_logs` 与幂等表 `mcp_idempotency_keys` 已迁移，`McpAuditService` / `McpIdempotencyService` RPC 可访问
- [ ] `php artisan mcp:prune-idempotency` 可执行（经 RPC 清理 qf-share 过期记录）；`schedule:list` 中可见每日 03:10 任务
- [ ] Server 已 `use AuditsToolCalls;`，调用任意读工具后 `mcp_audit_logs` 新增记录，`project` / `user_agent` / `mcp_client` 有值
- [ ] 写工具关闭时返回 `write_disabled` 且审计 `status=failed`、`error_code=write_disabled`
- [ ] 写工具成功响应带 `data.audit_id`；同键重放不重复调用上游，但会新增一条审计并回填本次 `audit_id`
- [ ] `MCP_WRITE_ENABLED` / `MCP_WRITE_DISABLED_TOOLS`、限流 / 幂等冲突 / pending 场景测试通过

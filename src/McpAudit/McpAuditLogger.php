<?php

declare(strict_types=1);

namespace ChiefGroup\LaravelShare\McpAudit;

use ChiefGroup\LaravelShare\McpAuditServiceFacade;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * MCP 读写操作审计日志（开箱即用，经 qf-share JSON-RPC 写入）
 *
 * 用法：
 *   app(McpAuditLogger::class)->record([
 *       'trace_id' => $traceId,
 *       'tool' => 'someWriteTool',
 *       'action' => 'process_xxx',
 *       'params' => [...],
 *       'status' => McpAuditLogger::STATUS_SUCCESS,
 *       'result' => [...],
 *   ]);
 *
 * 未显式传入的 operator_*、tenant_id、ip、user_agent、mcp_client、project 自动从当前请求、
 * 登录用户与配置（qf_share.mcp_audit）补全；params/result 默认脱敏（可调用 sanitizeUsing 覆盖）。
 * 审计写入失败只记 error 日志、返回 null，不阻断业务。
 */
class McpAuditLogger
{
    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    public const STATUS_PENDING = 'pending';

    public const PROJECT_FEIQUE = 1;

    public const PROJECT_QFPET = 2;

    /** @var Closure|null */
    private ?Closure $sanitizer = null;

    private ?McpAuditSanitizer $defaultSanitizer = null;

    /**
     * 注入自定义脱敏器（接收任意值，返回脱敏后的值）。
     */
    public function sanitizeUsing(callable $sanitizer): static
    {
        $this->sanitizer        = $sanitizer instanceof Closure ? $sanitizer : Closure::fromCallable($sanitizer);
        $this->defaultSanitizer = null;

        return $this;
    }

    /**
     * 记录一条审计日志。
     *
     * @param  array<string, mixed>  $attributes  字段口径见 App\JsonRpc\McpAuditService / mcp_audit_logs 表
     * @return int|null 审计记录 ID，写入失败返回 null（不阻断业务）
     */
    public function record(array $attributes): ?int
    {
        try {
            $payload = $this->payload($attributes);

            $result = McpAuditServiceFacade::save($payload);
            $id     = is_array($result) && is_numeric($result['id'] ?? null) ? (int) $result['id'] : 0;

            if ($id <= 0) {
                throw new RuntimeException('qf-share McpAuditService 返回缺少审计 ID');
            }

            return $id;
        } catch (Throwable $exception) {
            Log::error('MCP audit failed', [
                'trace_id'  => $attributes['trace_id'] ?? null,
                'tool'      => $attributes['tool'] ?? null,
                'exception' => $exception::class,
                'message'   => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function payload(array $attributes): array
    {
        $user      = auth()->user();
        $request   = request();
        $userAgent = $this->normalize($attributes['user_agent'] ?? $request->userAgent(), 512);
        $mcpClient = $this->normalize($attributes['mcp_client'] ?? McpClientContext::resolve(), 128);

        // 客户端信息与 User-Agent 任一缺失时互相兜底，保证两个字段尽量都有值
        $userAgent ??= $mcpClient;
        $mcpClient ??= is_string($userAgent) ? mb_substr($userAgent, 0, 128) : null;

        return [
            'project'               => $this->project($attributes['project'] ?? null),
            'trace_id'              => (string) ($attributes['trace_id'] ?? ''),
            'tool'                  => (string) ($attributes['tool'] ?? ''),
            'action'                => $attributes['action'] ?? null,
            'operator_id'           => $attributes['operator_id'] ?? $this->operatorId($user),
            'operator_account'      => $attributes['operator_account'] ?? $this->operatorAccount($user),
            'operator_roles'        => $attributes['operator_roles'] ?? $this->operatorRoles($user),
            'tenant_id'             => $attributes['tenant_id'] ?? $this->tenantId($user),
            'store_id'              => $attributes['store_id'] ?? null,
            'target_type'           => $attributes['target_type'] ?? null,
            'target_id'             => $attributes['target_id'] ?? null,
            'params_hash'           => $attributes['params_hash'] ?? null,
            'params_summary'        => $this->sanitize($attributes['params'] ?? []),
            'status'                => (string) ($attributes['status'] ?? self::STATUS_SUCCESS),
            'error_code'            => $attributes['error_code'] ?? null,
            'result_summary'        => $this->sanitize($attributes['result'] ?? null),
            'upstream_request_id'   => $attributes['upstream_request_id'] ?? null,
            'idempotency_key'       => $attributes['idempotency_key'] ?? null,
            'confirmation_token_id' => $attributes['confirmation_token_id'] ?? null,
            'ip'                    => $attributes['ip'] ?? $request->ip(),
            'user_agent'            => $userAgent,
            'mcp_client'            => $mcpClient,
            'duration_ms'           => $attributes['duration_ms'] ?? null,
            'created_at'            => now()->toDateTimeString(),
        ];
    }

    private function sanitize(mixed $value): mixed
    {
        if ($this->sanitizer !== null) {
            return ($this->sanitizer)($value);
        }

        return $this->defaultSanitizer()->value($value);
    }

    private function defaultSanitizer(): McpAuditSanitizer
    {
        if ($this->defaultSanitizer instanceof McpAuditSanitizer) {
            return $this->defaultSanitizer;
        }

        $config     = (array) config('qf_share.mcp_audit', []);
        $hideFields = (array) ($config['hide_fields'] ?? []);
        $maskFields = (array) ($config['mask_fields'] ?? []);

        return $this->defaultSanitizer = new McpAuditSanitizer(
            (int) ($config['max_chars'] ?? 2000),
            (int) ($config['max_items'] ?? 50),
            (int) ($config['max_depth'] ?? 6),
            $hideFields === [] ? McpAuditSanitizer::DEFAULT_HIDE_FIELDS : $hideFields,
            $maskFields === [] ? McpAuditSanitizer::DEFAULT_MASK_FIELDS : $maskFields,
        );
    }

    /**
     * 清空首尾空白并截断，空串返回 null。
     */
    private function normalize(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim($value), 0, $maxLength);
    }

    /**
     * 项目标识：1=飞雀 2=宠小皮，非法值回退飞雀，避免写入脏数据。
     */
    private function project(mixed $project): int
    {
        $project = $project === null ? config('qf_share.mcp_audit.project', self::PROJECT_FEIQUE) : $project;
        $project = is_numeric($project) ? (int) $project : self::PROJECT_FEIQUE;

        return in_array($project, [self::PROJECT_FEIQUE, self::PROJECT_QFPET], true)
            ? $project
            : self::PROJECT_FEIQUE;
    }

    private function operatorId(?Authenticatable $user): ?int
    {
        $identifier = $user?->getAuthIdentifier();

        return is_numeric($identifier) && (int) $identifier > 0 ? (int) $identifier : null;
    }

    private function operatorAccount(?Authenticatable $user): ?string
    {
        if ($user === null) {
            return null;
        }

        $account = data_get($user, 'mobile') ?: data_get($user, 'name') ?: data_get($user, 'username');

        return is_scalar($account) && (string) $account !== '' ? mb_substr((string) $account, 0, 64) : null;
    }

    /**
     * @return array<int, string>|null
     */
    private function operatorRoles(?Authenticatable $user): ?array
    {
        if ($user === null || ! method_exists($user, 'getRoleNames')) {
            return null;
        }

        try {
            $roles = $user->getRoleNames();
            $roles = is_object($roles) && method_exists($roles, 'all') ? $roles->all() : (array) $roles;
        } catch (Throwable) {
            return null;
        }

        $roles = array_values(array_filter($roles, 'is_scalar'));

        return $roles === [] ? null : array_map('strval', $roles);
    }

    private function tenantId(?Authenticatable $user): ?string
    {
        if ($user === null) {
            return null;
        }

        try {
            if (method_exists($user, 'tenantId')) {
                $tenantId = $user->tenantId();
            } else {
                $tenantId = data_get($user, 'tenant_id');
            }
        } catch (Throwable) {
            $tenantId = null;
        }

        return is_scalar($tenantId) && (string) $tenantId !== '' ? (string) $tenantId : null;
    }
}

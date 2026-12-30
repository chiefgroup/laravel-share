<?php

declare(strict_types=1);

namespace ChiefGroup\LaravelShare\McpWrite;

use ChiefGroup\LaravelShare\McpIdempotencyServiceFacade;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * 写操作幂等存储（经 qf-share McpIdempotencyService RPC 统一落 group 库）
 *
 * 同一「项目 + 工具 + 调用人 + 幂等键」只有一条记录，由 qf-share group 库唯一索引保证；
 * 参数哈希由 hashParams() 统一生成，防止同键不同参数被误判为重放。
 * 失败、processing 超时或已过期的同键重试由 qf-share 原子抢占；
 * 上游超时用 markPending() 标记，不允许自动重试，必须先用查询工具核对。
 * qf-share RPC 不可用时 begin() 抛出异常，由调用方 fail-closed 拒绝执行写操作。
 */
final class IdempotencyStore
{
    /**
     * operator_key 的身份域前缀：平台后台用户。
     */
    public const DOMAIN_ADMIN = 'admin';

    /**
     * operator_key 的身份域前缀：租户（门店）用户。
     */
    public const DOMAIN_STORE = 'store';

    /**
     * 生成带身份域前缀的 operator_key：admin:{user_id} / store:{tenant_id}:{user_id}
     *
     * @param  string  $domain  身份域，平台用 self::DOMAIN_ADMIN，租户用 self::DOMAIN_STORE
     * @param  string|int  $userId  用户 ID
     * @param  string|null  $tenantId  租户编号，租户身份必填
     *
     * @throws InvalidArgumentException 身份域或用户标识为空时
     */
    public static function operatorKey(string $domain, string|int $userId, ?string $tenantId = null): string
    {
        $domain   = strtolower(trim($domain));
        $userId   = trim((string) $userId);
        $tenantId = trim((string) ($tenantId ?? ''));

        if ($domain === '' || $userId === '') {
            throw new InvalidArgumentException('operatorKey 需要非空身份域与用户标识。');
        }

        // 租户身份必须带租户编号，避免不同租户的同名用户 ID 撞键
        if ($domain === self::DOMAIN_STORE && $tenantId === '') {
            throw new InvalidArgumentException('租户身份必须提供 tenantId。');
        }

        return $tenantId === ''
            ? $domain . ':' . $userId
            : $domain . ':' . $tenantId . ':' . $userId;
    }

    /**
     * 统一参数哈希：递归按键排序后 JSON 编码，排除幂等键与审计原因。
     *
     * @param  array<string, mixed>  $params  业务参数
     *
     * @throws JsonException 参数无法 JSON 序列化时
     */
    public static function hashParams(array $params): string
    {
        unset($params['idempotency_key'], $params['reason']);

        return hash('sha256', (string) json_encode(
            self::normalize($params),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    /**
     * @param  string  $tool  对外工具名
     * @param  string  $operatorKey  带身份域前缀的调用人标识，用 operatorKey() 生成
     * @param  string  $key  客户端传入的幂等键（8-64 位）
     * @param  array<string, mixed>  $params  业务参数（自动排除 idempotency_key / reason 后哈希）
     *
     * @throws InvalidArgumentException operatorKey 未带身份域前缀时
     * @throws JsonException 参数无法 JSON 序列化时
     * @throws RuntimeException qf-share RPC 不可用或返回结构异常时（fail-closed）
     */
    public function begin(string $tool, string $operatorKey, string $key, array $params): IdempotencyDecision
    {
        if (! str_contains($operatorKey, ':')) {
            throw new InvalidArgumentException('operatorKey 必须带身份域前缀，请用 IdempotencyStore::operatorKey() 生成。');
        }

        $paramsHash = self::hashParams($params);
        $ttl        = max(60, (int) config('qf_share.mcp_write.idempotency.ttl', 86400));
        $timeout    = max(30, (int) config('qf_share.mcp_write.idempotency.processing_timeout', 300));

        try {
            $result = McpIdempotencyServiceFacade::begin([
                'project'            => self::project(),
                'tool'               => $tool,
                'operator_key'       => $operatorKey,
                'idempotency_key'    => $key,
                'params_hash'        => $paramsHash,
                'ttl'                => $ttl,
                'processing_timeout' => $timeout,
            ]);
        } catch (Throwable $e) {
            Log::error('MCP idempotency begin failed', [
                'tool'         => $tool,
                'operator_key' => $operatorKey,
                'exception'    => $e::class,
                'message'      => $e->getMessage(),
            ]);

            throw new RuntimeException('幂等服务暂不可用，请稍后重试。', 0, $e);
        }

        if (! is_array($result) || ! isset($result['status']) || ! is_string($result['status'])) {
            Log::error('MCP idempotency begin returned invalid result', [
                'tool'   => $tool,
                'result' => $result,
            ]);

            throw new RuntimeException('幂等服务返回异常，请稍后重试。');
        }

        $record   = isset($result['record']) && is_array($result['record'])
            ? IdempotencyRecord::fromArray($result['record'])
            : null;
        $response = isset($result['response']) && is_array($result['response'])
            ? $result['response']
            : null;

        return new IdempotencyDecision($result['status'], $response, $record);
    }

    /**
     * 成功：只有记录仍由当前请求持有时才写入结果。
     *
     * @param  array<string, mixed>  $response  成功结果摘要，重放时原样返回
     * @return bool 是否写入成功；false 表示记录已被其他请求接管或转移失败
     */
    public function succeed(IdempotencyRecord $record, array $response): bool
    {
        return $this->transition('succeed', [
            'project'    => self::project(),
            'id'         => $record->id,
            'updated_at' => $record->updatedAt,
            'response'   => $response,
        ]);
    }

    /**
     * 上游超时或结果未知：标记 pending，禁止自动重试，等待查询核对或过期。
     *
     * @return bool 是否写入成功；false 表示记录已被其他请求接管或转移失败
     */
    public function markPending(IdempotencyRecord $record): bool
    {
        return $this->transition('markPending', [
            'project'    => self::project(),
            'id'         => $record->id,
            'updated_at' => $record->updatedAt,
        ]);
    }

    /**
     * 明确失败（确定上游未执行）：允许同键重试。
     *
     * @return bool 是否写入成功；false 表示记录已被其他请求接管或转移失败
     */
    public function fail(IdempotencyRecord $record): bool
    {
        return $this->transition('fail', [
            'project'    => self::project(),
            'id'         => $record->id,
            'updated_at' => $record->updatedAt,
        ]);
    }

    /**
     * 清理已过期幂等键（统一清理 qf-share group 库中的过期记录）。
     *
     * @throws RuntimeException qf-share RPC 不可用时
     */
    public function prune(): int
    {
        try {
            return (int) McpIdempotencyServiceFacade::prune([]);
        } catch (Throwable $e) {
            Log::error('MCP idempotency prune failed', [
                'exception' => $e::class,
                'message'   => $e->getMessage(),
            ]);

            throw new RuntimeException('幂等服务暂不可用，无法清理过期幂等键。', 0, $e);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function transition(string $method, array $payload): bool
    {
        try {
            $result = match ($method) {
                'succeed'     => McpIdempotencyServiceFacade::succeed($payload),
                'markPending' => McpIdempotencyServiceFacade::markPending($payload),
                'fail'        => McpIdempotencyServiceFacade::fail($payload),
                default       => false,
            };

            return (bool) $result;
        } catch (Throwable $e) {
            Log::error('MCP idempotency transition failed', [
                'method'    => $method,
                'id'        => $payload['id'] ?? null,
                'exception' => $e::class,
                'message'   => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * 项目标识：直接取调用项目 config('app.name')，与审计保持一致；缺省 unknown。
     */
    private static function project(): string
    {
        $project = config('app.name', 'unknown');
        $project = is_scalar($project) ? trim((string) $project) : '';

        return $project === '' ? 'unknown' : mb_substr($project, 0, 64);
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function normalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::normalize($item);
            }
        }

        return $value;
    }
}

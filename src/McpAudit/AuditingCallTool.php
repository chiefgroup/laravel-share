<?php

declare(strict_types=1);

namespace ChiefGroup\LaravelShare\McpAudit;

use Generator;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Throwable;

/**
 * laravel/mcp 的 tools/call 统一审计钩子（读、写工具都走这里）。
 *
 * - 工具执行完成后按结果信封统一记录：success / failed / pending、错误码、参数摘要与结果摘要；
 * - 写工具通过实现 ProvidesAuditMetadata 声明 action / target_type / target_id，并自动回填 audit_id；
 * - 请求参数中的 idempotency_key 自动抽取；operator/tenant/ip/user_agent/mcp_client/project 由
 *   McpAuditLogger 自动补全；审计失败只记 error 日志，不影响工具返回。
 */
final class AuditingCallTool extends CallTool
{
    /**
     * @return Generator<JsonRpcResponse>|JsonRpcResponse
     */
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $startedAt = microtime(true);
        $toolName  = $request->get('name');
        $tool      = is_string($toolName)
            ? $context->tools()->first(fn (Tool $item): bool => $item->name() === $toolName)
            : null;

        $response = parent::handle($request, $context);

        if ($tool === null || ! $this->shouldAudit()) {
            return $response;
        }

        if ($response instanceof Generator) {
            return $this->auditStream($tool, $request, $response, $startedAt);
        }

        $this->audit($tool, $request, $response, $startedAt);

        return $response;
    }

    /**
     * 统一工具调用审计开关；本地 STDIO/CLI 调试不写，单元测试环境允许通过开关启用。
     */
    private function shouldAudit(): bool
    {
        if (! (bool) config('qf_share.mcp_audit.enabled', true)) {
            return false;
        }

        return ! (app()->runningInConsole() && ! app()->runningUnitTests());
    }

    /**
     * @param  Generator<JsonRpcResponse>  $stream
     * @return Generator<JsonRpcResponse>
     */
    private function auditStream(Tool $tool, JsonRpcRequest $request, Generator $stream, float $startedAt): Generator
    {
        $last = null;

        try {
            foreach ($stream as $message) {
                $last = $message;
                yield $message;
            }
        } catch (Throwable $exception) {
            $meta = $this->meta($tool, $this->arguments($request));
            $this->record($tool, $request, $meta, McpAuditLogger::STATUS_FAILED, 'internal_error', [], $startedAt);
            throw $exception;
        }

        if ($last instanceof JsonRpcResponse) {
            $this->audit($tool, $request, $last, $startedAt);
        }
    }

    private function audit(Tool $tool, JsonRpcRequest $request, JsonRpcResponse $response, float $startedAt): void
    {
        [$status, $errorCode, $resultSummary] = $this->inspect($response);
        $meta = $this->meta($tool, $this->arguments($request));

        $auditId = $this->record($tool, $request, $meta, $status, $errorCode, $resultSummary, $startedAt);

        if ($meta['is_write']) {
            $this->injectAuditId($response, $auditId);
        }
    }

    /**
     * 业务元数据：优先取工具声明（action/target_type/target_id），未声明时按读/写给默认动作。
     *
     * @param  array<string, mixed>  $arguments
     * @return array{action:string, target_type:string|null, target_id:string|null, is_write:bool}
     */
    private function meta(Tool $tool, array $arguments): array
    {
        $declared = [];

        if ($tool instanceof ProvidesAuditMetadata) {
            try {
                $result = $tool->auditMetadata($arguments);

                if (is_array($result)) {
                    $declared = $result;
                }
            } catch (Throwable) {
                $declared = [];
            }
        }

        $isDestructive = ($tool->annotations()['destructiveHint'] ?? false) === true;
        $action        = $this->scalarString($declared['action'] ?? null);
        $targetType    = $this->scalarString($declared['target_type'] ?? null);
        $targetId      = $this->scalarString($declared['target_id'] ?? null);

        return [
            'action'      => $action ?? ($isDestructive ? 'write' : 'read'),
            'target_type' => $targetType,
            'target_id'   => $targetId,
            'is_write'    => $isDestructive || $tool instanceof ProvidesAuditMetadata,
        ];
    }

    /**
     * @param  array{action:string, target_type:string|null, target_id:string|null, is_write:bool}  $meta
     * @param  array<string, mixed>  $resultSummary
     */
    private function record(Tool $tool, JsonRpcRequest $request, array $meta, string $status, ?string $errorCode, array $resultSummary, float $startedAt): ?int
    {
        $arguments = $this->arguments($request);
        $storeId   = isset($arguments['store_id']) && is_numeric($arguments['store_id']) && (int) $arguments['store_id'] > 0
            ? (int) $arguments['store_id']
            : null;

        return app(McpAuditLogger::class)->record([
            'trace_id'        => $this->traceId(),
            'tool'            => $tool->name(),
            'action'          => $meta['action'],
            'target_type'     => $meta['target_type'],
            'target_id'       => $meta['target_id'],
            'store_id'        => $storeId,
            'idempotency_key' => $this->idempotencyKey($arguments),
            'params_hash'     => $this->paramsHash($arguments),
            'params'          => $arguments,
            'status'          => $status,
            'error_code'      => $errorCode,
            'result'          => $resultSummary,
            'user_agent'      => request()->userAgent(),
            'mcp_client'      => McpClientContext::resolve($request),
            'duration_ms'     => max(0, (int) round((microtime(true) - $startedAt) * 1000)),
        ]);
    }

    /**
     * 追踪编号：优先复用请求属性/请求头里的 trace id（与 trace.id 中间件一致），否则生成并写回。
     */
    private function traceId(): string
    {
        $request = request();

        foreach ([$request->attributes->get('trace_id'), $request->header('X-Trace-Id')] as $candidate) {
            if (is_string($candidate) && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $candidate) === 1) {
                $request->attributes->set('trace_id', $candidate);

                return $candidate;
            }
        }

        $traceId = (string) Str::uuid();
        $request->attributes->set('trace_id', $traceId);

        return $traceId;
    }

    /**
     * @return array<string, mixed>
     */
    private function arguments(JsonRpcRequest $request): array
    {
        $arguments = $request->get('arguments');

        return is_array($arguments) ? $arguments : [];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function idempotencyKey(array $arguments): ?string
    {
        $value = $arguments['idempotency_key'] ?? null;

        if (! is_scalar($value)) {
            return null;
        }

        $key = trim((string) $value);

        return $key === '' ? null : mb_substr($key, 0, 64);
    }

    /**
     * 写工具成功响应自动回填本次调用的 audit_id（含重放调用；无 data 时跳过）。
     */
    private function injectAuditId(JsonRpcResponse $response, ?int $auditId): void
    {
        $result = $response->content['result'] ?? null;

        if (! is_array($result) || ($result['isError'] ?? false) === true) {
            return;
        }

        $structured = $result['structuredContent'] ?? null;

        if (! is_array($structured) || ! is_array($structured['data'] ?? null)) {
            return;
        }

        $structured['data']['audit_id'] = $auditId;
        $result['structuredContent']    = $structured;

        if (is_array($result['content'] ?? null)) {
            foreach ($result['content'] as $index => $content) {
                if (! is_array($content) || ($content['type'] ?? null) !== 'text' || ! is_string($content['text'] ?? null)) {
                    continue;
                }

                $decoded = json_decode($content['text'], true);

                if (! is_array($decoded) || ! is_array($decoded['data'] ?? null)) {
                    continue;
                }

                $decoded['data']['audit_id'] = $auditId;

                try {
                    $result['content'][$index]['text'] = json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } catch (Throwable) {
                    // 单条镜像文本编码失败不影响 structuredContent 中的 audit_id
                }
            }
        }

        $response->content['result'] = $result;
    }

    /**
     * 解析工具结果信封：isError / error.code → 状态与错误码，成功时提取精简结果摘要。
     *
     * @return array{0:string, 1:string|null, 2:array<string, mixed>}
     */
    private function inspect(JsonRpcResponse $response): array
    {
        $result = $response->content['result'] ?? null;

        if (! is_array($result)) {
            return [McpAuditLogger::STATUS_FAILED, 'internal_error', []];
        }

        $payload = $this->payloadFromResult($result);
        $isError = ($result['isError'] ?? false) === true;

        if (! $isError && is_array($payload) && array_key_exists('error', $payload)) {
            $isError = true;
        }

        if ($isError) {
            $error = is_array($payload) ? ($payload['error'] ?? null) : null;
            $code  = is_array($error) && is_string($error['code'] ?? null) && $error['code'] !== ''
                ? $error['code']
                : 'internal_error';
            $code  = mb_substr($code, 0, 32);

            return [
                $code === 'pending' ? McpAuditLogger::STATUS_PENDING : McpAuditLogger::STATUS_FAILED,
                $code,
                [],
            ];
        }

        return [McpAuditLogger::STATUS_SUCCESS, null, $this->summarize($payload)];
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>|null
     */
    private function payloadFromResult(array $result): ?array
    {
        $structured = $result['structuredContent'] ?? null;

        if (is_array($structured)) {
            return $structured;
        }

        $text = $result['content'][0]['text'] ?? null;

        if (! is_string($text) || $text === '') {
            return null;
        }

        $decoded = json_decode($text, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * 成功结果摘要只记结构信息（列表条数/详情/总数/键名）及写工具变更摘要，不落业务数据本体。
     *
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function summarize(?array $payload): array
    {
        if ($payload === null) {
            return [];
        }

        $summary = [];
        $data    = array_key_exists('data', $payload) ? $payload['data'] : $payload;

        if (is_array($data)) {
            if (is_array($data['list'] ?? null)) {
                $summary['list_count'] = count($data['list']);
            }

            if (array_key_exists('detail', $data)) {
                $summary['has_detail'] = $data['detail'] !== null;
            }

            if (is_array($data['pagination'] ?? null) && isset($data['pagination']['total'])) {
                $summary['total'] = (int) $data['pagination']['total'];
            }

            if (isset($data['status']) && is_scalar($data['status'])) {
                $summary['status'] = (string) $data['status'];
            }

            if (is_array($data['change'] ?? null)) {
                if (isset($data['change']['target_type']) && is_scalar($data['change']['target_type'])) {
                    $summary['target_type'] = (string) $data['change']['target_type'];
                }

                if (isset($data['change']['target_id']) && is_scalar($data['change']['target_id'])) {
                    $summary['target_id'] = (string) $data['change']['target_id'];
                }
            }

            if ($summary === []) {
                $summary['keys'] = array_slice(array_map('strval', array_keys($data)), 0, 20);
            }
        }

        if (is_array($payload['warnings'] ?? null) && $payload['warnings'] !== []) {
            $summary['warning_count'] = count($payload['warnings']);
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function paramsHash(array $arguments): ?string
    {
        try {
            return hash('sha256', json_encode($arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (Throwable) {
            return null;
        }
    }

    private function scalarString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}

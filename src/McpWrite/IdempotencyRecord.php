<?php

declare(strict_types=1);

namespace ChiefGroup\LaravelShare\McpWrite;

/**
 * 幂等记录（qf-share RPC 返回的快照）
 */
final readonly class IdempotencyRecord
{
    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    public const STATUS_PENDING = 'pending';

    /**
     * @param  array<string, mixed>|null  $response
     */
    public function __construct(
        public int $id,
        public string $project,
        public string $status,
        public ?array $response = null,
        public ?string $updatedAt = null,
        public ?string $expiresAt = null,
        public ?string $tool = null,
        public ?string $operatorKey = null,
        public ?string $idempotencyKey = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (int) ($data['id'] ?? 0),
            project: isset($data['project']) && is_scalar($data['project']) ? (string) $data['project'] : '',
            status: (string) ($data['status'] ?? ''),
            response: isset($data['response']) && is_array($data['response']) ? $data['response'] : null,
            updatedAt: isset($data['updated_at']) && is_scalar($data['updated_at'])
                ? (string) $data['updated_at']
                : null,
            expiresAt: isset($data['expires_at']) && is_scalar($data['expires_at'])
                ? (string) $data['expires_at']
                : null,
            tool: isset($data['tool']) && is_scalar($data['tool']) ? (string) $data['tool'] : null,
            operatorKey: isset($data['operator_key']) && is_scalar($data['operator_key'])
                ? (string) $data['operator_key']
                : null,
            idempotencyKey: isset($data['idempotency_key']) && is_scalar($data['idempotency_key'])
                ? (string) $data['idempotency_key']
                : null,
        );
    }

    public function getKey(): int
    {
        return $this->id;
    }
}

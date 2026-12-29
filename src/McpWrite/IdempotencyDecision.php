<?php

declare(strict_types=1);

namespace ChiefGroup\LaravelShare\McpWrite;

/**
 * 幂等检查结果
 *
 * started：首次或失败/超时后重试，可以继续执行；
 * replay：同键已成功，直接返回缓存结果；
 * conflict：同键参数不一致或记录异常，应返回 idempotency_conflict；
 * in_progress：同键仍在处理中，应返回 conflict 并提示稍后查询；
 * pending：上游结果未知，不自动重试，应返回 pending 并提示先查询核对。
 */
final readonly class IdempotencyDecision
{
    public const STARTED = 'started';

    public const REPLAY = 'replay';

    public const CONFLICT = 'conflict';

    public const IN_PROGRESS = 'in_progress';

    public const PENDING = 'pending';

    /**
     * @param  array<string, mixed>|null  $response  成功结果摘要，仅 replay 时有值
     */
    public function __construct(
        public string $status,
        public ?array $response = null,
        public ?IdempotencyRecord $record = null,
    ) {}

    public function started(): bool
    {
        return $this->status === self::STARTED;
    }

    public function replay(): bool
    {
        return $this->status === self::REPLAY;
    }

    public function conflict(): bool
    {
        return $this->status === self::CONFLICT;
    }

    public function inProgress(): bool
    {
        return $this->status === self::IN_PROGRESS;
    }

    public function pending(): bool
    {
        return $this->status === self::PENDING;
    }
}

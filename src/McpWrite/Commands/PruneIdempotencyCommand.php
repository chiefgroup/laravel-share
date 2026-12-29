<?php

declare(strict_types=1);

namespace ChiefGroup\LaravelShare\McpWrite\Commands;

use ChiefGroup\LaravelShare\McpWrite\IdempotencyStore;
use Illuminate\Console\Command;
use Throwable;

/**
 * 清理已过期的 MCP 写操作幂等键。
 *
 * 随 laravel/mcp MCP 项目由 McpServiceProvider 自动注册并每日 03:10 调度；
 * 也可手动执行 `php artisan mcp:prune-idempotency`。
 */
class PruneIdempotencyCommand extends Command
{
    protected $signature = 'mcp:prune-idempotency';

    protected $description = '清理已过期的 MCP 写操作幂等键';

    public function handle(IdempotencyStore $store): int
    {
        try {
            $deleted = $store->prune();
        } catch (Throwable $e) {
            $this->error('清理过期幂等键失败: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info("已清理 {$deleted} 条过期幂等键。");

        return self::SUCCESS;
    }
}

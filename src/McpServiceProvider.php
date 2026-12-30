<?php

declare(strict_types=1);

namespace ChiefGroup\LaravelShare;

use ChiefGroup\LaravelShare\McpAudit\McpAuditLogger;
use ChiefGroup\LaravelShare\McpWrite\Commands\PruneIdempotencyCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * MCP 审计与写操作治理服务提供者（非延迟加载）：
 * - 合并包默认 qf_share 配置（审计开关、写开关/限流/幂等；project 取调用项目 app.name）；
 * - 注册 McpAuditLogger 单例；
 * - 为 MCP 项目注册幂等清理命令与调度（幂等表统一在 qf-share group 库）。
 */
class McpServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/qf_share.php', 'qf_share');

        $this->app->singleton(McpAuditLogger::class, static fn (): McpAuditLogger => new McpAuditLogger());
    }

    public function boot(): void
    {
        // 仅安装了 laravel/mcp 的 MCP 项目注册清理命令和每日调度，避免影响非 MCP 业务应用
        if (! class_exists(\Laravel\Mcp\Server::class)) {
            return;
        }

        $this->commands([PruneIdempotencyCommand::class]);

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('mcp:prune-idempotency')
                ->dailyAt('03:10')
                ->withoutOverlapping();
        });
    }
}

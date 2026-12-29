<?php

declare(strict_types=1);

namespace ChiefGroup\LaravelShare\McpWrite;

use Illuminate\Support\Facades\RateLimiter as Limiter;

/**
 * 工具级限流（写操作用）
 *
 * 按「工具 + 调用人」独立计数，额度取 config('qf_share.mcp_write.rate_limit')：
 * tools.{tool} 可覆盖默认的 max_attempts / decay_seconds。幂等重放不应
 * 调用 attempt()，避免重复提交消耗写配额。
 */
final class ToolRateLimiter
{
    /**
     * @return bool 是否放行；false 时应返回 rate_limited
     */
    public function attempt(string $tool, string $operatorKey): bool
    {
        $key = $this->key($tool, $operatorKey);

        if (Limiter::tooManyAttempts($key, $this->maxAttempts($tool))) {
            return false;
        }

        Limiter::hit($key, $this->decaySeconds($tool));

        return true;
    }

    public function availableIn(string $tool, string $operatorKey): int
    {
        return Limiter::availableIn($this->key($tool, $operatorKey));
    }

    public function maxAttempts(string $tool): int
    {
        return max(1, (int) config(
            "qf_share.mcp_write.rate_limit.tools.{$tool}.max_attempts",
            config('qf_share.mcp_write.rate_limit.max_attempts', 10),
        ));
    }

    public function decaySeconds(string $tool): int
    {
        return max(1, (int) config(
            "qf_share.mcp_write.rate_limit.tools.{$tool}.decay_seconds",
            config('qf_share.mcp_write.rate_limit.decay_seconds', 60),
        ));
    }

    private function key(string $tool, string $operatorKey): string
    {
        return 'mcp:write_rate:' . $tool . ':' . $operatorKey;
    }
}

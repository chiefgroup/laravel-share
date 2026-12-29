<?php

declare(strict_types=1);

namespace ChiefGroup\LaravelShare\McpAudit;

use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Enums\MetaKey;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Throwable;

/**
 * MCP 客户端标识解析与缓存（laravel/mcp 项目使用）。
 *
 * 客户端信息有两个来源：
 * - 2026-07-28 协议在每次请求的 `_meta['io.modelcontextprotocol/clientInfo']` 中携带；
 * - 2025 及更早的 initialize 握手只在 initialize 请求里带 `clientInfo`，后续 tools/call 不再携带，
 *   因此收到 initialize 时按会话/令牌/用户缓存，后续请求按同一维度取回。
 *
 * 都取不到时退回 User-Agent；仍为空才返回 null。缓存异常不影响业务请求。
 */
final class McpClientContext
{
    private const CACHE_PREFIX = 'mcp:client-info:';

    /**
     * 与 MCP 令牌默认有效期（7 天）对齐。
     */
    private const CACHE_TTL_SECONDS = 604800;

    /**
     * 记住请求携带的客户端信息（initialize 握手与每次请求的 _meta 都会经过这里）。
     */
    public static function remember(JsonRpcRequest $request): void
    {
        $client = self::fromMeta($request->meta()) ?? self::fromParams($request->get('clientInfo'));

        if ($client !== null) {
            self::store($client);
        }
    }

    /**
     * 解析当前调用的 MCP 客户端标识（name/version，退回 User-Agent）。
     */
    public static function resolve(?JsonRpcRequest $request = null): ?string
    {
        if ($request !== null) {
            $client = self::fromMeta($request->meta()) ?? self::fromParams($request->get('clientInfo'));

            if ($client !== null) {
                self::store($client);

                return $client;
            }
        }

        $mcpRequest = app()->bound('mcp.request') ? app('mcp.request') : null;

        if ($mcpRequest instanceof McpRequest) {
            $client = self::fromMeta($mcpRequest->meta());

            if ($client !== null) {
                self::store($client);

                return $client;
            }
        }

        foreach (self::cacheKeys() as $key) {
            try {
                $cached = Cache::get($key);
            } catch (Throwable) {
                continue;
            }

            if (is_string($cached) && trim($cached) !== '') {
                return mb_substr(trim($cached), 0, 128);
            }
        }

        $userAgent = request()->userAgent();

        return is_string($userAgent) && trim($userAgent) !== ''
            ? mb_substr(trim($userAgent), 0, 128)
            : null;
    }

    /**
     * 把解析结果写入当前会话/令牌/用户对应的缓存键。
     */
    private static function store(string $client): void
    {
        foreach (self::cacheKeys() as $key) {
            try {
                Cache::put($key, $client, self::CACHE_TTL_SECONDS);
            } catch (Throwable) {
                // 缓存故障不能影响业务请求，仅失去跨请求的客户端信息记忆
            }
        }
    }

    /**
     * 当前请求可用的缓存维度：会话 ID、令牌（带/不带 UA）、用户+端点、本地进程兜底。
     *
     * @return list<string>
     */
    private static function cacheKeys(): array
    {
        $keys = [];

        try {
            $request = request();
            $session = $request->header('Mcp-Session-Id');

            if (is_string($session) && trim($session) !== '') {
                $keys[] = self::CACHE_PREFIX . 'session:' . hash('sha256', trim($session));
            }

            $token = $request->bearerToken();

            if (is_string($token) && $token !== '') {
                $userAgent = $request->userAgent();

                if (is_string($userAgent) && trim($userAgent) !== '') {
                    $keys[] = self::CACHE_PREFIX . 'token:' . hash('sha256', $token) . ':ua:' . hash('sha256', trim($userAgent));
                }

                $keys[] = self::CACHE_PREFIX . 'token:' . hash('sha256', $token);
            }

            $user       = auth()->user();
            $identifier = $user?->getAuthIdentifier();

            if (is_scalar($identifier) && (string) $identifier !== '') {
                $keys[] = self::CACHE_PREFIX . 'user:' . hash('sha256', (string) $identifier . '|' . $request->path());
            }
        } catch (Throwable) {
            // 请求上下文不可用时只保留本地键，不阻断审计
        }

        // 本地 STDIO/CLI 进程内没有令牌维度，用进程本地键兜底；HTTP 不带令牌时不得读共享缓存，避免串客户端
        if (app()->runningInConsole()) {
            $keys[] = self::CACHE_PREFIX . 'local';
        }

        return array_values(array_unique($keys));
    }

    /**
     * 从请求 _meta 的 clientInfo 提取。
     *
     * @param  array<string, mixed>|null  $meta
     */
    private static function fromMeta(?array $meta): ?string
    {
        if ($meta === null) {
            return null;
        }

        return self::format($meta[MetaKey::CLIENT_INFO->value] ?? $meta['clientInfo'] ?? null);
    }

    /**
     * 从 initialize params 的 clientInfo 提取。
     */
    private static function fromParams(mixed $clientInfo): ?string
    {
        return self::format($clientInfo);
    }

    /**
     * 统一成 name/version（缺版本时只留 name），最长 128 字符。
     */
    private static function format(mixed $clientInfo): ?string
    {
        if (is_string($clientInfo)) {
            $trimmed = trim($clientInfo);

            if ($trimmed === '') {
                return null;
            }

            $decoded = json_decode($trimmed, true);

            if (! is_array($decoded)) {
                return mb_substr($trimmed, 0, 128);
            }

            $clientInfo = $decoded;
        }

        if (! is_array($clientInfo)) {
            return null;
        }

        $name    = is_scalar($clientInfo['name'] ?? null) ? trim((string) $clientInfo['name']) : '';
        $version = is_scalar($clientInfo['version'] ?? null) ? trim((string) $clientInfo['version']) : '';

        if ($name === '') {
            return $version === '' ? null : mb_substr($version, 0, 128);
        }

        $client = $version === ''
            ? $name
            : (str_contains($name, '/') ? "{$name} {$version}" : "{$name}/{$version}");

        return mb_substr($client, 0, 128);
    }
}

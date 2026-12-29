<?php

declare(strict_types=1);

namespace ChiefGroup\LaravelShare\McpAudit;

/**
 * 工具可选实现：声明本次调用的业务审计元数据。
 *
 * 读写审计统一由 AuditingCallTool 在 tools/call 完成后自动落库，
 * 工具只需声明 action / target_type / target_id 等业务字段，无需关心落库时机与失败处理。
 */
interface ProvidesAuditMetadata
{
    /**
     * @param  array<string, mixed>  $arguments  本次 tools/call 的入参
     * @return array{action?: string|null, target_type?: string|null, target_id?: string|int|null}
     */
    public function auditMetadata(array $arguments): array;
}

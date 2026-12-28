<?php

declare(strict_types=1);

namespace ChiefGroup\LaravelShare;

use Illuminate\Support\Facades\Facade;

/**
 * 文本或 OSS 图片审核，场景配置由业务端提供。
 *
 * @method static array check(string $scene, string $type, string $content, string $dataId, array $sceneConfig) 单条审核
 * @method static array checkBatch(string $scene, string $type, array $contents, string $batchId, array $sceneConfig) 同类型批量审核，按输入顺序返回结果
 */
class ContentModerationServiceFacade extends Facade
{
    /**
     * 获取容器中的内容审核 RPC 服务名。
     *
     * @return string 内容审核服务标识
     */
    public static function getFacadeAccessor(): string
    {
        return 'ContentModerationService';
    }
}

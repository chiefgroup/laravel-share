<?php


namespace ChiefGroup\LaravelShare;
use Illuminate\Support\Facades\Facade;

/**
 * Class McpAuditServiceFacade
 *
 * @method static array save(array $data)
 */
class McpAuditServiceFacade extends Facade
{
    /**
     * @return string
     */
    public static function getFacadeAccessor()
    {
        return 'McpAuditService';
    }
}

<?php

declare(strict_types=1);

namespace ChiefGroup\LaravelShare;

use Illuminate\Support\Facades\Facade;

/**
 * @method static array begin(array $data)
 * @method static bool succeed(array $data)
 * @method static bool fail(array $data)
 * @method static bool markPending(array $data)
 * @method static int prune(array $data)
 * @method static array search(array $params)
 */
class McpIdempotencyServiceFacade extends Facade
{
    public static function getFacadeAccessor(): string
    {
        return 'McpIdempotencyService';
    }
}

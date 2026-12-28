<?php


namespace ChiefGroup\LaravelShare;
use Illuminate\Support\Facades\Facade;

/**
 * Class OssServiceFacade
 *
 * @method static string getAccessUrl(string $object, int $timeout = 600)
 * @method static string getObjectUrl(string $object)
 * @method static string getCustomDomainUrl(string $object, string $project = '')
 * @method static bool doesObjectExist(string $object)
 * @method static void objectAcl(string $object, string $acl)
 * @method static void deleteObject(string $object)
 * @method static int deleteObjects(array $objects)
 * @method static string|array getSignedUrlObject($object, int $timeout = 3600, bool $flag = false, array $options = [])
 * @method static string clientSignature(string $content)
 * @method static array uploadSign(string $code, string $dir, int $expireIn = 7200, ?string $acl = null)
 * @method static string uploadFromUrl(string $code, string $url, string $acl = 'public-read')
 * @method static array putObjects(string $code, array $objects, string $acl = 'public-read')
 * @method static string|null playList(string $srcObject, string $type = '540p')
 * @method static string playSignUrl(string $object, string $type = '540p', int $timeout = 3600)
 * @method static string|null asyncProcessObject(string $object, string $type = '')
 * @method static mixed buildPlaylist(string $srcObject, string $profile = '720p', array $params = [])
 * @method static array recognizeQrCode(string|list<string> $object) 单张 OSS 图片返回码列表；批量最多 5 张，按输入顺序返回 codes、error、elapsed_ms
 * @method static array videoInfo(string $object)
 * @method static string[] listObjects(string $prefix, int $limit = 100, string $marker = '')
 * @method static bool putObjectContent(string $key, string $content, string $contentType = 'application/vnd.apple.mpegurl')
 * @method static string playSignPlaylist(string $object, int $timeout = 600)
 * @method static int deletePrefix(string $prefix)
 * @method static mixed request(string $method, array $args = [])
 */
class OssServiceFacade extends Facade
{
    /**
     * @return string
     */
    public static function getFacadeAccessor()
    {
        return 'OssService';
    }
}
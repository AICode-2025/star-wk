<?php
declare(strict_types=1);

namespace app\storage;

use RuntimeException;

/**
 * 存储驱动工厂：local（本地临时，server/runtime/storage）与 cos（生产 COS 私有桶）按配置切换。
 */
final class StorageFactory
{
    public const DRIVERS = ['local', 'cos'];

    public static function driverName(): string
    {
        $name = strtolower(trim((string) config('storage.default', env('STORAGE_DRIVER', 'local'))));
        if (!in_array($name, self::DRIVERS, true)) {
            throw new RuntimeException('不支持的存储驱动: ' . $name);
        }

        return $name;
    }

    public static function make(?string $driver = null): StorageInterface
    {
        $name = $driver !== null && trim($driver) !== '' ? strtolower(trim($driver)) : self::driverName();
        if (!in_array($name, self::DRIVERS, true)) {
            throw new RuntimeException('不支持的存储驱动: ' . $name);
        }
        if ($name === 'cos') {
            $cos = config('storage.cos', []);

            return new CosStorage(is_array($cos) ? $cos : []);
        }

        $secret = (string) config('download.local_secret', '');

        return new LocalStorage(self::localRoot(), '/api/downloads/local', $secret);
    }

    public static function localRoot(): string
    {
        $root = trim((string) config('storage.local.root', ''));
        if ($root === '') {
            $root = trim((string) config('upload.local_root', ''));
        }
        if ($root === '') {
            $root = root_path('runtime/storage');
        }

        return rtrim($root, '/\\');
    }

    /**
     * 本地临时存储仅允许非生产环境；生产环境强制走 COS，避免 local 驱动误用于线上。
     */
    public static function localAllowed(): bool
    {
        $appEnv = strtolower(trim((string) env('APP_ENV', 'local')));

        return $appEnv !== 'production';
    }
}

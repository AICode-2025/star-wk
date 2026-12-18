<?php
declare(strict_types=1);

namespace app\storage;

interface StorageInterface
{
    /**
     * @return array{key:string,size:int}
     */
    public function put(string $key, string $content, array $options = []): array;

    public function get(string $key): string;

    public function delete(string $key): bool;

    public function exists(string $key): bool;

    public function url(string $key, int $ttl = 600): string;
}

<?php
declare(strict_types=1);

namespace app\support;

use think\Response;

final class ApiResponse
{
    public static function requestId(): string
    {
        $app = app();
        if ($app->has('request_id')) {
            return (string) $app->make('request_id');
        }

        return 'req_' . date('Ymd') . '_' . bin2hex(random_bytes(8));
    }

    public static function success(
        mixed $data = null,
        string $message = 'ok',
        int $httpStatus = 200,
        array $headers = []
    ): Response {
        return self::make(0, $message, $data, $httpStatus, $headers);
    }

    public static function error(
        int $code,
        string $message,
        int $httpStatus = 400,
        mixed $data = null,
        array $headers = []
    ): Response {
        return self::make($code, $message, $data, $httpStatus, $headers);
    }

    private static function make(
        int $code,
        string $message,
        mixed $data,
        int $httpStatus,
        array $headers
    ): Response {
        $requestId = self::requestId();
        $body = [
            'code'       => $code,
            'message'    => $message,
            'data'       => $data,
            'request_id' => $requestId,
        ];

        return Response::create($body, 'json', $httpStatus)
            ->header(array_merge(['X-Request-Id' => $requestId], $headers));
    }
}

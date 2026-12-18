<?php
declare(strict_types=1);

namespace app;

use app\exception\BusinessException;
use app\support\ApiResponse;
use think\exception\Handle;
use think\exception\HttpException;
use think\exception\ValidateException;
use think\Request;
use think\Response;
use think\exception\HttpResponseException;

class ExceptionHandle extends Handle
{
    public function render(Request $request, \Throwable $e): Response
    {
        if ($e instanceof HttpResponseException) {
            return $e->getResponse();
        }

        if ($e instanceof ValidateException) {
            $error = $e->getError();
            if (is_array($error)) {
                $error = (string) reset($error);
            }
            return ApiResponse::error(40001, (string) $error ?: '参数校验失败', 422);
        }

        if ($e instanceof BusinessException) {
            return ApiResponse::error(
                $e->getBizCode(),
                $e->getMessage(),
                $e->getHttpStatus(),
                $e->getData(),
                $e->getHeaders()
            );
        }

        if ($e instanceof HttpException) {
            $status = $e->getStatusCode();
            [$code, $message] = match ($status) {
                401     => [40101, '未登录或登录已过期'],
                403     => [40301, '无权限'],
                404     => [40401, '接口不存在'],
                405     => [40501, '请求方法不允许'],
                429     => [42901, '请求过于频繁'],
                default => [$status * 100, $e->getMessage() ?: '请求失败'],
            };

            return ApiResponse::error($code, $message, $status, null, $e->getHeaders());
        }

        \think\facade\Log::error(sprintf(
            'request_id=%s %s: %s at %s:%d',
            ApiResponse::requestId(),
            get_class($e),
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        ));

        return ApiResponse::error(50000, '服务内部错误', 500);
    }
}

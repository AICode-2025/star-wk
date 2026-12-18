<?php
declare(strict_types=1);

namespace app\exception;

class BusinessException extends \RuntimeException
{
    /**
     * @param array<string, string> $headers 需附加到错误响应的响应头（如限流 Retry-After / X-RateLimit-*）
     */
    public function __construct(
        private int $httpStatus,
        private int $bizCode,
        string $message,
        private mixed $data = null,
        private array $headers = []
    ) {
        parent::__construct($message, $bizCode);
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getBizCode(): int
    {
        return $this->bizCode;
    }

    public function getData(): mixed
    {
        return $this->data;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }
}

<?php
declare(strict_types=1);

namespace app\payment;

/**
 * 支付金额换算（接口/渠道整数分 ↔ 库表/支付宝元字符串）。
 * 全程字符串与整数运算，禁止浮点；上限 9999999999.99 元（999999999999 分）。
 */
final class PaymentAmount
{
    public const MAX_CENTS = 999999999999;

    /**
     * 严格解析元字符串（如支付宝 total_amount）：最多 2 位小数，不接受负号/空白/科学计数/前导零。
     */
    public static function yuanToCents(string $yuan): ?int
    {
        if ($yuan === '' || preg_match('/\A\d{1,10}(\.\d{1,2})?\z/', $yuan) !== 1) {
            return null;
        }
        if (strlen($yuan) > 1 && $yuan[0] === '0' && $yuan[1] !== '.') {
            return null;
        }
        $parts = explode('.', $yuan, 2);
        $intPart = (int) $parts[0];
        $fracPart = str_pad($parts[1] ?? '', 2, '0', STR_PAD_RIGHT);
        $cents = $intPart * 100 + (int) $fracPart;
        if ($cents < 0 || $cents > self::MAX_CENTS) {
            return null;
        }

        return $cents;
    }

    /**
     * 整数分 → 元字符串（固定两位小数），负数或越界抛异常。
     */
    public static function yuanFromCents(int $cents): string
    {
        if ($cents < 0 || $cents > self::MAX_CENTS) {
            throw new \InvalidArgumentException('金额超出允许范围');
        }

        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * 库表 decimal(10,2) 字符串严格转整数分；格式非法或越界返回 null。
     */
    public static function centsFromDecimalStrict(string $amount): ?int
    {
        if (preg_match('/\A\d{1,10}\.\d{2}\z/', $amount) !== 1) {
            return null;
        }
        if (strlen($amount) > 1 && $amount[0] === '0' && $amount[1] !== '.') {
            return null;
        }

        return self::yuanToCents($amount);
    }
}

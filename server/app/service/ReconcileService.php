<?php
declare(strict_types=1);

namespace app\service;

use app\payment\WechatPayClient;
use app\support\InputValidator;
use think\facade\Db;

/**
 * 每日对账（pay_reconcile_daily）：拉取微信支付账单（缺凭据用 mock 账单），
 * 与本地订单/支付记录比对，写 pay_reconcile_diff（唯一键 + INSERT IGNORE 幂等重跑）。
 * 对账只写差异表，不改订单/支付/权益。
 */
class ReconcileService
{
    public const PROVIDER = 'wechat';
    public const DIFF_TYPES = ['missing_local', 'missing_provider', 'amount_mismatch', 'status_mismatch'];

    private WechatPayClient $client;

    public function __construct(?WechatPayClient $client = null)
    {
        $this->client = $client ?? new WechatPayClient();
    }

    /**
     * @return array<string, mixed>
     */
    public function run(string $bizDate): array
    {
        if (!$this->isValidDate($bizDate)) {
            throw new \InvalidArgumentException('biz_date 必须为 YYYY-MM-DD 合法日期');
        }

        $localMap = $this->localOrdersForDate($bizDate);
        $mock = $this->client->isMock();
        if ($mock) {
            $csv = $this->mockBillCsv($bizDate, $localMap);
        } else {
            $csv = $this->client->fetchTradeBillCsv($bizDate);
        }
        $providerRows = $csv === '' ? [] : $this->parseBillCsv($csv);
        $diffs = $this->compare($localMap, $providerRows);

        $inserted = 0;
        $skipped = 0;
        $byType = array_fill_keys(self::DIFF_TYPES, 0);
        foreach ($diffs as $diff) {
            $type = (string) $diff['diff_type'];
            $byType[$type] = ($byType[$type] ?? 0) + 1;
            $affected = $this->insertDiff($bizDate, $diff);
            if ($affected > 0) {
                $inserted++;
            } else {
                $skipped++;
            }
        }

        return [
            'provider'       => self::PROVIDER,
            'biz_date'       => $bizDate,
            'mock'           => $mock,
            'provider_rows'  => count($providerRows),
            'local_orders'   => count($localMap),
            'local_paid'     => count(array_filter($localMap, static fn (array $row): bool => (bool) $row['successful'])),
            'diff_total'     => count($diffs),
            'diff_inserted'  => $inserted,
            'diff_skipped'   => $skipped,
            'by_type'        => $byType,
        ];
    }

    /**
     * 解析微信交易账单 CSV（按表头列名取数；忽略 ` 开头的汇总行）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function parseBillCsv(string $csv): array
    {
        $rows = [];
        $text = (string) preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $header = null;
        $idx = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $cols = str_getcsv($line);
            $cols = array_map(static fn ($c): string => trim((string) $c), $cols);
            if ($header === null) {
                if (!in_array('商户订单号', $cols, true)) {
                    continue;
                }
                $header = $cols;
                $idx = [
                    'order_no'       => $this->findColumn($header, ['商户订单号']),
                    'transaction_id' => $this->findColumn($header, ['微信订单号', '交易单号']),
                    'status'         => $this->findColumn($header, ['交易状态']),
                    'amount'         => $this->findColumn($header, ['订单金额', '应结订单金额']),
                    'mch_id'         => $this->findColumn($header, ['商户号']),
                    'trade_time'     => $this->findColumn($header, ['交易时间']),
                ];
                if ($idx['order_no'] < 0 || $idx['status'] < 0) {
                    throw new \RuntimeException('微信账单表头无法识别');
                }
                continue;
            }
            if (str_starts_with($line, '`') || str_contains($line, '总交易单数')) {
                continue;
            }
            $orderNo = $cols[$idx['order_no']] ?? '';
            if ($orderNo === '') {
                continue;
            }
            $amountRaw = $idx['amount'] >= 0 ? (string) ($cols[$idx['amount']] ?? '0') : '0';
            $rows[] = [
                'order_no'       => $orderNo,
                'transaction_id' => $idx['transaction_id'] >= 0 ? (string) ($cols[$idx['transaction_id']] ?? '') : '',
                'status'         => strtoupper($idx['status'] >= 0 ? (string) ($cols[$idx['status']] ?? '') : ''),
                'amount_cents'   => InputValidator::centsFromDecimal($amountRaw),
                'mch_id'         => $idx['mch_id'] >= 0 ? (string) ($cols[$idx['mch_id']] ?? '') : '',
                'trade_time'     => $idx['trade_time'] >= 0 ? (string) ($cols[$idx['trade_time']] ?? '') : '',
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function localOrdersForDate(string $date): array
    {
        $orders = Db::table('order')
            ->whereRaw('DATE(`created_at`) = ? OR DATE(`updated_at`) = ?', [$date, $date])
            ->select()
            ->toArray();

        $paidOrderIds = Db::table('payment_record')
            ->whereRaw('DATE(`paid_at`) = ?', [$date])
            ->column('order_id');
        $existingIds = array_map(static fn (array $o): int => (int) $o['order_id'], $orders);
        $missingIds = array_values(array_diff(array_map('intval', $paidOrderIds), $existingIds));
        if ($missingIds !== []) {
            foreach (Db::table('order')->whereIn('order_id', $missingIds)->select()->toArray() as $order) {
                $orders[] = $order;
            }
        }

        $ids = array_map(static fn (array $o): int => (int) $o['order_id'], $orders);
        $payMap = [];
        if ($ids !== []) {
            $payments = Db::table('payment_record')
                ->whereIn('order_id', $ids)
                ->where('status', 'success')
                ->order('payment_id', 'desc')
                ->select()
                ->toArray();
            foreach ($payments as $payment) {
                $oid = (int) $payment['order_id'];
                if (!isset($payMap[$oid])) {
                    $payMap[$oid] = $payment;
                }
            }
        }

        $map = [];
        foreach ($orders as $order) {
            $oid = (int) $order['order_id'];
            $payment = $payMap[$oid] ?? null;
            $status = (string) $order['status'];
            $successful = in_array($status, ['paid', 'fulfilled', 'refunding', 'refunded'], true) || $payment !== null;
            $map[(string) $order['order_no']] = [
                'order_id'       => $oid,
                'order_no'       => (string) $order['order_no'],
                'amount_cents'   => InputValidator::centsFromDecimal((string) $order['amount']),
                'status'         => $status,
                'successful'     => $successful,
                'transaction_id' => $payment !== null ? (string) ($payment['transaction_id'] ?? '') : '',
                'payment_status' => $payment !== null ? (string) ($payment['status'] ?? '') : '',
                'paid_at'        => $payment !== null && ($payment['paid_at'] ?? null) !== null
                    ? (string) $payment['paid_at']
                    : null,
                'created_at'     => (string) $order['created_at'],
            ];
        }

        return $map;
    }

    /**
     * @param array<string, array<string, mixed>> $localMap
     * @param array<int, array<string, mixed>>    $providerRows
     * @return array<int, array<string, mixed>>
     */
    private function compare(array $localMap, array $providerRows): array
    {
        $diffs = [];
        $providerByOrderNo = [];
        foreach ($providerRows as $row) {
            $orderNo = (string) $row['order_no'];
            if ($orderNo === '' || isset($providerByOrderNo[$orderNo])) {
                continue;
            }
            $providerByOrderNo[$orderNo] = $row;
        }

        foreach ($providerByOrderNo as $orderNo => $provider) {
            $pStatus = (string) $provider['status'];
            $pAmount = (int) $provider['amount_cents'];
            $pTx = (string) $provider['transaction_id'];

            if (!isset($localMap[$orderNo])) {
                $diffs[] = $this->diff(
                    'missing_local',
                    null,
                    $orderNo,
                    '',
                    $pTx,
                    null,
                    $pAmount,
                    '',
                    $pStatus,
                    '渠道有交易，本地无订单'
                );
                continue;
            }

            $local = $localMap[$orderNo];
            $lAmount = (int) $local['amount_cents'];
            $lStatus = (string) $local['status'];
            $lTx = (string) $local['transaction_id'];
            $isLocalPaid = in_array($lStatus, ['paid', 'fulfilled', 'refunding', 'refunded'], true)
                || (bool) $local['successful'];

            if ($lAmount !== $pAmount) {
                $diffs[] = $this->diff(
                    'amount_mismatch',
                    $local['order_id'],
                    $orderNo,
                    $lTx,
                    $pTx,
                    $lAmount,
                    $pAmount,
                    $lStatus,
                    $pStatus,
                    sprintf('金额不一致：本地 %d 分，渠道 %d 分', $lAmount, $pAmount)
                );
            }
            if ($pStatus === 'SUCCESS' && !$isLocalPaid) {
                $diffs[] = $this->diff(
                    'status_mismatch',
                    $local['order_id'],
                    $orderNo,
                    $lTx,
                    $pTx,
                    $lAmount,
                    $pAmount,
                    $lStatus,
                    $pStatus,
                    '渠道已支付，本地未支付/未履约'
                );
            } elseif ($pStatus !== '' && $pStatus !== 'SUCCESS' && $isLocalPaid) {
                $diffs[] = $this->diff(
                    'status_mismatch',
                    $local['order_id'],
                    $orderNo,
                    $lTx,
                    $pTx,
                    $lAmount,
                    $pAmount,
                    $lStatus,
                    $pStatus,
                    sprintf('状态不一致：本地 %s，渠道 %s', $lStatus, $pStatus)
                );
            } elseif ($pStatus === 'SUCCESS' && $isLocalPaid && $pTx !== '' && $lTx !== '' && $pTx !== $lTx) {
                $diffs[] = $this->diff(
                    'status_mismatch',
                    $local['order_id'],
                    $orderNo,
                    $lTx,
                    $pTx,
                    $lAmount,
                    $pAmount,
                    $lStatus,
                    $pStatus,
                    '交易号不一致'
                );
            }
        }

        foreach ($localMap as $orderNo => $local) {
            if (!$local['successful']) {
                continue;
            }
            if (isset($providerByOrderNo[$orderNo])) {
                continue;
            }
            $diffs[] = $this->diff(
                'missing_provider',
                $local['order_id'],
                $orderNo,
                (string) $local['transaction_id'],
                '',
                (int) $local['amount_cents'],
                null,
                (string) $local['status'],
                '',
                '本地已支付，渠道账单无记录'
            );
        }

        return $diffs;
    }

    /**
     * @return array<string, mixed>
     */
    private function diff(
        string $type,
        ?int $orderId,
        string $orderNo,
        string $localTxnId,
        string $providerTxnId,
        ?int $localAmountCents,
        ?int $providerAmountCents,
        string $localStatus,
        string $providerStatus,
        string $note
    ): array {
        return [
            'diff_type'               => $type,
            'order_id'                => $orderId,
            'order_no'                => $orderNo,
            'local_transaction_id'    => $localTxnId,
            'provider_transaction_id' => $providerTxnId,
            'local_amount_cents'      => $localAmountCents,
            'provider_amount_cents'   => $providerAmountCents,
            'local_status'            => $localStatus,
            'provider_status'         => $providerStatus,
            'note'                    => mb_substr($note, 0, 255),
        ];
    }

    /**
     * @param array<string, mixed> $diff
     */
    private function insertDiff(string $bizDate, array $diff): int
    {
        $now = date('Y-m-d H:i:s');
        $localAmount = $diff['local_amount_cents'] === null
            ? null
            : InputValidator::decimalFromCents((int) $diff['local_amount_cents']);
        $providerAmount = $diff['provider_amount_cents'] === null
            ? null
            : InputValidator::decimalFromCents((int) $diff['provider_amount_cents']);
        $sql = "INSERT IGNORE INTO `pay_reconcile_diff` "
            . "(`provider`, `biz_date`, `diff_type`, `status`, `order_id`, `order_no`, `local_transaction_id`, "
            . "`provider_transaction_id`, `local_amount`, `provider_amount`, `local_status`, `provider_status`, "
            . "`note`, `created_at`, `updated_at`) "
            . "VALUES (?, ?, ?, 'pending', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

        return (int) Db::execute($sql, [
            self::PROVIDER,
            $bizDate,
            (string) $diff['diff_type'],
            $diff['order_id'],
            (string) $diff['order_no'],
            (string) $diff['local_transaction_id'],
            (string) $diff['provider_transaction_id'],
            $localAmount,
            $providerAmount,
            (string) $diff['local_status'],
            (string) $diff['provider_status'],
            (string) $diff['note'],
            $now,
            $now,
        ]);
    }

    /**
     * 缺凭据 mock 账单：按本地当日已支付订单生成同格式 CSV。
     *
     * @param array<string, array<string, mixed>> $localMap
     */
    private function mockBillCsv(string $bizDate, array $localMap): string
    {
        $header = '交易时间,公众账号ID,商户号,特约商户号,设备号,微信订单号,商户订单号,用户标识,交易类型,交易状态,付款银行,货币种类,应结订单金额,代金券金额,微信退款单号,商户退款单号,退款金额,充值券退款金额,退款类型,退款状态,商品名称,商户数据包,手续费,费率,订单金额,申请退款金额,费率备注';
        $lines = [$header];
        foreach ($localMap as $order) {
            if (!$order['successful']) {
                continue;
            }
            $txn = $order['transaction_id'] !== ''
                ? (string) $order['transaction_id']
                : 'MOCKTX' . $order['order_no'];
            $amount = InputValidator::decimalFromCents((int) $order['amount_cents']);
            $time = $order['paid_at'] ?? ($order['created_at'] !== '' ? $order['created_at'] : $bizDate . ' 00:00:00');
            $lines[] = $this->csvLine([
                $time, 'mock_appid', 'mock_mchid', '0', '', $txn, (string) $order['order_no'],
                'mock_openid', 'JSAPI', 'SUCCESS', 'OTHERS', 'CNY', $amount, '0.00', '', '',
                '0.00', '0.00', '', '', 'mock', '', '0.00', '0.00', $amount, '0.00', '',
            ]);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<int, string> $row
     */
    private function csvLine(array $row): string
    {
        $escaped = array_map(static function (string $value): string {
            if (str_contains($value, ',') || str_contains($value, '"') || str_contains($value, "\n")) {
                return '"' . str_replace('"', '""', $value) . '"';
            }

            return $value;
        }, $row);

        return implode(',', $escaped);
    }

    /**
     * @param string[] $header
     * @param string[] $names
     */
    private function findColumn(array $header, array $names): int
    {
        foreach ($names as $name) {
            $index = array_search($name, $header, true);
            if ($index !== false) {
                return (int) $index;
            }
        }

        return -1;
    }

    private function isValidDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }
        $dt = \DateTime::createFromFormat('Y-m-d', $value);

        return $dt !== false && $dt->format('Y-m-d') === $value;
    }
}

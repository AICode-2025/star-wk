<?php
declare(strict_types=1);

/**
 * 积分签到域单测（ScoreService + 数据库；openapi.yaml 2.0.0，/score 3 path / 3 op）。
 * 覆盖：路由/控制器静态核对、业务参数未配置 422/42218 且不写流水、配置后概览与签到、
 *       激励视频校验 422/42217、非 0/1 422/40002、重复签到 409/40902、幂等键（同 key 同体/异体）、
 *       积分流水与账户余额同事务且 balance_after 一致、积分明细分页/筛选/排序/越权隔离。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/score/score_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\BusinessParamService;
use app\service\ScoreService;
use think\facade\Db;

$passed = 0;
$failed = 0;

function sAssert(bool $cond, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

function sExpectBiz(callable $fn, int $http, int $code, string $name, array $fieldKeys = []): void
{
    try {
        $fn();
        sAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $ok = $e->getHttpStatus() === $http && $e->getBizCode() === $code;
        $fields = $e->getData()['fields'] ?? [];
        foreach ($fieldKeys as $key) {
            if (!is_array($fields) || !array_key_exists($key, $fields)) {
                $ok = false;
            }
        }
        sAssert(
            $ok,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        sAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

$suffix = bin2hex(random_bytes(4));
$userIds = [];
$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai'));
$today = $now->format('Y-m-d');
$nowSql = $now->format('Y-m-d H:i:s');
$yesterdaySql = $now->modify('-1 day')->format('Y-m-d H:i:s');
$settingBackup = Db::table('setting')->where('key', BusinessParamService::SETTING_KEY)->find();
$service = new ScoreService();

try {
    // 0. 静态核对：路由注册与控制器方法
    $serverRoot = dirname(__DIR__, 2);
    $routeSource = (string) file_get_contents($serverRoot . '/route/app.php');
    sAssert(
        str_contains($routeSource, "Route::get('api/score/summary', '\\app\\api\\controller\\Score@summary')")
        && str_contains($routeSource, "Route::post('api/score/sign', '\\app\\api\\controller\\Score@sign')")
        && str_contains($routeSource, "Route::get('api/score/records', '\\app\\api\\controller\\Score@records')"),
        '路由文件注册 3 条积分域接口'
    );
    $controllerSource = (string) file_get_contents($serverRoot . '/app/api/controller/Score.php');
    sAssert(
        str_contains($controllerSource, 'function summary(')
        && str_contains($controllerSource, 'function sign(')
        && str_contains($controllerSource, 'function records('),
        'Score 控制器实现 summary/sign/records'
    );

    // 准备测试用户
    foreach ([1, 2, 3] as $i) {
        $userIds[] = (int) Db::table('user')->insertGetId([
            'nickname'   => "score-user{$i}-{$suffix}",
            'avatar'     => '',
            'status'     => 1,
            'created_at' => $nowSql,
            'updated_at' => $nowSql,
        ]);
    }
    [$userId, $userId2, $userId3] = $userIds;

    // 1. 未配置业务参数：概览业务字段为 null（不以 0 兜底），签到返回 422/42218 且不写流水
    Db::table('setting')->where('key', BusinessParamService::SETTING_KEY)->delete();
    $summaryUnset = $service->summary($userId);
    sAssert(
        array_key_exists('sign_score', $summaryUnset) && $summaryUnset['sign_score'] === null
        && $summaryUnset['sign_video_required'] === null
        && $summaryUnset['today_unlock_limit'] === null
        && $summaryUnset['creation_reward_score'] === null,
        '未配置业务参数：概览可空字段为 null',
        json_encode($summaryUnset, JSON_UNESCAPED_UNICODE) ?: ''
    );
    sAssert(
        $summaryUnset['user_score'] === 0
        && $summaryUnset['today_score'] === 0
        && $summaryUnset['today_signed'] === false
        && $summaryUnset['sign_days'] === 0
        && $summaryUnset['today_unlock_count'] === 0
        && is_string($summaryUnset['updated_at'])
        && str_contains((string) $summaryUnset['updated_at'], '+08:00'),
        '未配置业务参数：统计字段为 0/false，updated_at 为 RFC3339'
    );
    sExpectBiz(
        fn () => $service->signIn($userId, ['is_video_finish' => 1]),
        422,
        42218,
        '未配置 sign_in_score/sign_video_required 签到返回 422/42218'
    );
    sAssert(
        (int) Db::table('user_signin')->where('user_id', $userId)->count() === 0
        && (int) Db::table('score_record')->where('user_id', $userId)->count() === 0
        && (int) Db::table('user_score_account')->where('user_id', $userId)->count() === 0,
        '未配置业务参数：不写签到记录、积分流水与账户'
    );

    // 只配置 sign_in_score、缺 sign_video_required：仍 422/42218
    Db::table('setting')->insert([
        'key'        => BusinessParamService::SETTING_KEY,
        'value'      => (string) json_encode(['sign_in_score' => 10], JSON_UNESCAPED_UNICODE),
        'type'       => 'json',
        'version'    => 1,
        'created_at' => $nowSql,
        'updated_at' => $nowSql,
    ]);
    sExpectBiz(
        fn () => $service->signIn($userId, ['is_video_finish' => 1]),
        422,
        42218,
        '仅配置 sign_in_score、缺 sign_video_required 仍返回 422/42218'
    );

    // 2. 配置完整业务参数
    $params = [
        'sign_in_score'         => 15,
        'sign_video_required'   => true,
        'unlock_daily_limit'    => 3,
        'creation_reward_score' => 20,
    ];
    Db::table('setting')->where('key', BusinessParamService::SETTING_KEY)->update([
        'value'      => (string) json_encode($params, JSON_UNESCAPED_UNICODE),
        'type'       => 'json',
        'updated_at' => $nowSql,
    ]);
    $summaryConfigured = $service->summary($userId);
    sAssert(
        $summaryConfigured['sign_score'] === 15
        && $summaryConfigured['sign_video_required'] === true
        && $summaryConfigured['today_unlock_limit'] === 3
        && $summaryConfigured['creation_reward_score'] === 20,
        '配置后概览按业务参数返回数值/布尔',
        json_encode($summaryConfigured, JSON_UNESCAPED_UNICODE) ?: ''
    );

    // 3. 请求校验与视频校验
    sExpectBiz(
        fn () => $service->signIn($userId, ['is_video_finish' => 2]),
        422,
        40002,
        'is_video_finish 非 0/1 返回 422/40002',
        ['is_video_finish']
    );
    sExpectBiz(
        fn () => $service->signIn($userId, []),
        422,
        42217,
        'sign_video_required=true 且未完成视频返回 422/42217'
    );
    sAssert(
        (int) Db::table('user_signin')->where('user_id', $userId)->count() === 0
        && (int) Db::table('score_record')->where('user_id', $userId)->count() === 0,
        '视频未完成不写签到记录与积分流水'
    );

    // 4. 签到成功：签到记录 + 账户余额 + 积分流水同事务且 balance_after 一致
    $signed = $service->signIn($userId, ['is_video_finish' => 1]);
    sAssert(
        $signed['score'] === 15
        && $signed['user_score'] === 15
        && $signed['today_score'] === 15
        && $signed['signed_date'] === $today
        && is_string($signed['created_at'])
        && str_contains((string) $signed['created_at'], '+08:00'),
        '签到成功返回 ScoreSignData',
        json_encode($signed, JSON_UNESCAPED_UNICODE) ?: ''
    );
    $signinRows = Db::table('user_signin')->where('user_id', $userId)->select()->toArray();
    $recordRows = Db::table('score_record')->where('user_id', $userId)->select()->toArray();
    $accountRow = Db::table('user_score_account')->where('user_id', $userId)->find();
    sAssert(
        count($signinRows) === 1
        && (int) $signinRows[0]['score'] === 15
        && (string) $signinRows[0]['sign_date'] === $today,
        '签到记录写入 user_signin（自然日 + 积分）'
    );
    sAssert(
        is_array($accountRow) && (int) $accountRow['balance'] === 15
        && count($recordRows) === 1
        && (string) $recordRows[0]['type'] === 'sign_in'
        && (int) $recordRows[0]['score'] === 15
        && (int) $recordRows[0]['balance_after'] === (int) $accountRow['balance'],
        '积分账户余额与 score_record.balance_after 一致'
    );

    // 5. 同日重复签到：409/40902，不重复加分
    sExpectBiz(
        fn () => $service->signIn($userId, ['is_video_finish' => 1]),
        409,
        40902,
        '同日重复签到返回 409/40902'
    );
    $balanceAfterRepeat = (int) Db::table('user_score_account')->where('user_id', $userId)->value('balance');
    sAssert(
        (int) Db::table('user_signin')->where('user_id', $userId)->count() === 1
        && (int) Db::table('score_record')->where('user_id', $userId)->count() === 1
        && $balanceAfterRepeat === 15,
        '重复签到不新增记录与积分'
    );

    // 6. 概览统计：今日正向积分、累计签到天数、今日解锁次数
    Db::table('score_record')->insert([
        'user_id'       => $userId,
        'type'          => 'resource_unlock',
        'score'         => -5,
        'balance_after' => 10,
        'remark'        => '积分解锁资源',
        'resource_id'   => 900001,
        'order_no'      => null,
        'created_at'    => $nowSql,
    ]);
    Db::table('score_record')->insert([
        'user_id'       => $userId,
        'type'          => 'referral',
        'score'         => 7,
        'balance_after' => 17,
        'remark'        => '推荐奖励',
        'resource_id'   => null,
        'order_no'      => null,
        'created_at'    => $nowSql,
    ]);
    Db::table('score_record')->insert([
        'user_id'       => $userId,
        'type'          => 'sign_in',
        'score'         => 100,
        'balance_after' => 117,
        'remark'        => '昨日签到',
        'resource_id'   => null,
        'order_no'      => null,
        'created_at'    => $yesterdaySql,
    ]);
    $summaryAfter = $service->summary($userId);
    sAssert(
        $summaryAfter['user_score'] === 15
        && $summaryAfter['today_score'] === 22
        && $summaryAfter['today_signed'] === true
        && $summaryAfter['sign_days'] === 1
        && $summaryAfter['today_unlock_count'] === 1,
        '签到后概览：today_score 仅统计今日正向积分，sign_days/today_unlock_count 正确',
        json_encode($summaryAfter, JSON_UNESCAPED_UNICODE) ?: ''
    );

    // 7. 积分明细：分页/筛选/排序/仅本人
    Db::table('score_record')->insert([
        'user_id'       => $userId2,
        'type'          => 'referral',
        'score'         => 999,
        'balance_after' => 999,
        'remark'        => '他人积分',
        'resource_id'   => null,
        'order_no'      => null,
        'created_at'    => $nowSql,
    ]);
    $pageAll = $service->listRecords($userId, null, null, 1, 20);
    sAssert(
        $pageAll['total'] === 4 && count($pageAll['list']) === 4
        && $pageAll['page'] === 1 && $pageAll['page_size'] === 20,
        '积分明细分页：仅返回本人 4 条流水',
        json_encode($pageAll, JSON_UNESCAPED_UNICODE) ?: ''
    );
    sAssert(
        $pageAll['list'][0]['type'] === 'referral'
        && $pageAll['list'][0]['score'] === 7
        && isset($pageAll['list'][0]['score_record_id'], $pageAll['list'][0]['remark'], $pageAll['list'][0]['created_at'])
        && array_key_exists('resource_id', $pageAll['list'][0])
        && array_key_exists('order_no', $pageAll['list'][0]),
        '积分明细默认 created_at:desc 且字段齐全'
    );
    $unlockRow = null;
    foreach ($pageAll['list'] as $row) {
        if ($row['type'] === 'resource_unlock') {
            $unlockRow = $row;
            break;
        }
    }
    sAssert(
        is_array($unlockRow) && $unlockRow['score'] === -5 && $unlockRow['resource_id'] === 900001
        && $unlockRow['order_no'] === null,
        '积分明细保留扣减负值与关联资源'
    );
    $pageFiltered = $service->listRecords($userId, 'referral', null, 1, 20);
    sAssert(
        $pageFiltered['total'] === 1 && count($pageFiltered['list']) === 1
        && $pageFiltered['list'][0]['type'] === 'referral' && $pageFiltered['list'][0]['score'] === 7,
        '积分明细按 type=referral 筛选'
    );
    $pageAsc = $service->listRecords($userId, null, 'created_at:asc', 1, 20);
    sAssert(
        $pageAsc['total'] === 4
        && count($pageAsc['list']) === 4
        && $pageAsc['list'][0]['score'] === 100
        && $pageAsc['list'][0]['created_at'] <= $pageAsc['list'][3]['created_at'],
        '积分明细 sort=created_at:asc 生效'
    );
    $page2 = $service->listRecords($userId, null, null, 2, 2);
    sAssert(
        $page2['total'] === 4 && count($page2['list']) === 2
        && $page2['page'] === 2 && $page2['page_size'] === 2,
        '积分明细分页 page/page_size 生效'
    );
    sExpectBiz(
        fn () => $service->listRecords($userId, 'unknown_type', null, 1, 20),
        422,
        40002,
        '积分明细 type 非法返回 422/40002',
        ['type']
    );
    sExpectBiz(
        fn () => $service->listRecords($userId, null, 'score:desc', 1, 20),
        422,
        40001,
        '积分明细 sort 非法返回 422/40001',
        ['sort']
    );

    // 8. 幂等键：同 key 同请求体返回首次结果；同 key 异请求体 409/40901；长度非法 422/40001
    $idemKey = 'score-sign-' . $suffix;
    $first = $service->signIn($userId2, ['is_video_finish' => 1], $idemKey);
    $replay = $service->signIn($userId2, ['is_video_finish' => 1], $idemKey);
    sAssert(
        $first['score'] === 15 && $replay === $first
        && (int) Db::table('user_signin')->where('user_id', $userId2)->count() === 1
        && (int) Db::table('score_record')->where('user_id', $userId2)->where('type', 'sign_in')->count() === 1,
        '幂等键：同 key 同请求体返回首次结果且不重复加分',
        json_encode($replay, JSON_UNESCAPED_UNICODE) ?: ''
    );
    sExpectBiz(
        fn () => $service->signIn($userId2, ['is_video_finish' => 0], $idemKey),
        409,
        40901,
        '幂等键：同 key 不同请求体返回 409/40901'
    );
    sExpectBiz(
        fn () => $service->signIn($userId3, ['is_video_finish' => 1], 'short'),
        422,
        40001,
        'Idempotency-Key 长度非法返回 422/40001',
        ['Idempotency-Key']
    );

    // 9. sign_video_required=false：无需视频直接签到成功
    Db::table('setting')->where('key', BusinessParamService::SETTING_KEY)->update([
        'value'      => (string) json_encode(array_merge($params, ['sign_video_required' => false]), JSON_UNESCAPED_UNICODE),
        'updated_at' => $nowSql,
    ]);
    $noVideo = $service->signIn($userId3, []);
    sAssert(
        $noVideo['score'] === 15 && $noVideo['user_score'] === 15 && $noVideo['today_score'] === 15,
        'sign_video_required=false 时省略 is_video_finish 签到成功'
    );
} catch (Throwable $e) {
    sAssert(false, '未捕获异常', get_class($e) . ': ' . $e->getMessage());
} finally {
    if (is_array($settingBackup)) {
        Db::table('setting')->where('key', BusinessParamService::SETTING_KEY)->delete();
        Db::table('setting')->insert($settingBackup);
    } else {
        Db::table('setting')->where('key', BusinessParamService::SETTING_KEY)->delete();
    }
    foreach ($userIds as $uid) {
        Db::table('score_record')->where('user_id', $uid)->delete();
        Db::table('user_signin')->where('user_id', $uid)->delete();
        Db::table('user_score_account')->where('user_id', $uid)->delete();
        Db::table('user')->where('user_id', $uid)->delete();
    }
}

echo PHP_EOL . "score_unit: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);

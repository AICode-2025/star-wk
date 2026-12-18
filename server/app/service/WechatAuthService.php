<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\PurchaseGuidance;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * C 端微信登录：仅微信 code 登录，不做独立注册。
 * 账号打通：unionid 优先匹配 user_auth.unionid，未命中按 (platform=mp-weixin, openid)，仍未命中新建 user + user_auth。
 */
class WechatAuthService
{
    public const PLATFORM_MP = 'mp-weixin';

    /**
     * @return array<string, mixed>
     */
    public function login(array $data, string $platform, string $os): array
    {
        $code = InputValidator::requireString($data, 'code', 128);
        $session = (new WechatMiniService())->code2Session($code);
        $openid = (string) $session['openid'];
        $unionid = $session['unionid'] !== null ? (string) $session['unionid'] : null;
        $now = date('Y-m-d H:i:s');
        $isNewUser = false;
        $userId = 0;
        $user = null;

        Db::startTrans();
        try {
            $authByUnionid = null;
            if ($unionid !== null && $unionid !== '') {
                $authByUnionid = Db::table('user_auth')
                    ->where('unionid', $unionid)
                    ->order('auth_id', 'asc')
                    ->find();
            }
            $authByOpenid = Db::table('user_auth')
                ->where('platform', self::PLATFORM_MP)
                ->where('openid', $openid)
                ->find();

            if ($authByUnionid !== null) {
                $userId = (int) $authByUnionid['user_id'];
                if ($authByOpenid === null) {
                    Db::table('user_auth')->insert([
                        'user_id'    => $userId,
                        'platform'   => self::PLATFORM_MP,
                        'openid'     => $openid,
                        'unionid'    => $unionid,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    $patch = ['updated_at' => $now];
                    if ((int) $authByOpenid['user_id'] !== $userId) {
                        $patch['user_id'] = $userId;
                    }
                    if ((string) ($authByOpenid['unionid'] ?? '') !== (string) $unionid) {
                        $patch['unionid'] = $unionid;
                    }
                    Db::table('user_auth')->where('auth_id', (int) $authByOpenid['auth_id'])->update($patch);
                }
            } elseif ($authByOpenid !== null) {
                $userId = (int) $authByOpenid['user_id'];
                if ($unionid !== null && (string) ($authByOpenid['unionid'] ?? '') !== $unionid) {
                    Db::table('user_auth')->where('auth_id', (int) $authByOpenid['auth_id'])->update([
                        'unionid'    => $unionid,
                        'updated_at' => $now,
                    ]);
                }
            } else {
                $userId = (int) Db::table('user')->insertGetId([
                    'nickname'   => '',
                    'avatar'     => '',
                    'status'     => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                Db::table('user_auth')->insert([
                    'user_id'    => $userId,
                    'platform'   => self::PLATFORM_MP,
                    'openid'     => $openid,
                    'unionid'    => $unionid,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $isNewUser = true;
            }

            $user = Db::table('user')->where('user_id', $userId)->find();
            if ($user === null) {
                throw new BusinessException(401, 40101, '账号不可用');
            }
            if ((int) $user['status'] !== 1) {
                throw new BusinessException(401, 40101, '账号已禁用');
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $ttl = max(1, (int) config('jwt.ttl', 2592000));
        $token = (new JwtService())->issue($userId);

        return [
            'token'       => $token,
            'expires_at'  => date('c', time() + $ttl),
            'expires_in'  => $ttl,
            'user'        => $this->formatUser($user),
            'is_new_user' => $isNewUser,
            'purchase'    => PurchaseGuidance::forContext($platform, $os),
            'mock'        => (bool) $session['mock'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function me(int $userId, string $platform, string $os): array
    {
        $user = Db::table('user')->where('user_id', $userId)->find();
        if ($user === null || (int) $user['status'] !== 1) {
            throw new BusinessException(401, 40101, '账号不可用或未登录');
        }

        return [
            'user'       => $this->formatUser($user),
            'membership' => $this->membershipSummary($userId),
            'purchase'   => PurchaseGuidance::forContext($platform, $os),
        ];
    }

    /**
     * @return array{is_member: bool, plan_id: ?int, plan_name: ?string, expire_at: ?string, monthly_free_quota: int, free_quota_used: int, free_quota_remaining: int, free_quota_reset_at: ?string}
     */
    public function membershipSummary(int $userId): array
    {
        $membership = new MembershipService();
        $quota = $membership->freeQuotaSummary($userId);
        $active = $membership->activeMembership($userId);
        if ($active === null) {
            return array_merge([
                'is_member' => false,
                'plan_id'   => null,
                'plan_name' => null,
                'expire_at' => null,
            ], $quota);
        }
        $expireAt = $active['expire_at'] !== null
            ? TimeFormat::rfc3339((string) $active['expire_at'])
            : null;

        return array_merge([
            'is_member' => true,
            'plan_id'   => $active['plan_id'],
            'plan_name' => $active['plan_name'],
            'expire_at' => $expireAt,
        ], $quota);
    }

    /**
     * @return array{user_id: int, nickname: string, avatar: string, status: string, created_at: string}
     */
    public function formatUser(array $user): array
    {
        return [
            'user_id'    => (int) $user['user_id'],
            'nickname'   => (string) ($user['nickname'] ?? ''),
            'avatar'     => (string) ($user['avatar'] ?? ''),
            'status'     => (int) $user['status'] === 1 ? 'active' : 'disabled',
            'created_at' => TimeFormat::rfc3339((string) $user['created_at']),
        ];
    }
}

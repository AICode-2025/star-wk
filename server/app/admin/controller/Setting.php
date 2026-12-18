<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\SettingService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Setting extends BaseController
{
    public function getMembershipSettings(): Response
    {
        $data = (new SettingService())->getMembershipSettings();

        return ApiResponse::success($data);
    }

    public function updateMembershipSettings(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new SettingService())->updateMembershipSettings($this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    /**
     * 已废弃：仅历史兼容读取会员全域解锁开关，不参与访问判定/权益授予。
     */
    public function getMembershipUnlocksAll(): Response
    {
        $data = (new SettingService())->getMembershipUnlocksAll();

        return ApiResponse::success($data);
    }

    /**
     * 已废弃：仅历史兼容写入会员全域解锁开关，不参与访问判定/权益授予。
     */
    public function updateMembershipUnlocksAll(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new SettingService())->setMembershipUnlocksAll($this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function getLinkDomainWhitelist(): Response
    {
        $data = (new SettingService())->getLinkDomainWhitelistSetting();

        return ApiResponse::success($data);
    }

    public function updateLinkDomainWhitelist(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new SettingService())->updateLinkDomainWhitelist($this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    /**
     * 读取广告位配置（contracts/admin.yaml /settings/ad-slots；权限 setting.manage）。
     */
    public function getAdSlotSetting(): Response
    {
        $data = (new SettingService())->getAdSlotSetting();

        return ApiResponse::success($data);
    }

    /**
     * 更新广告位配置（confirm=true + expected_version 乐观锁 + 审计 setting.update）。
     */
    public function updateAdSlotSetting(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new SettingService())->updateAdSlotSetting($this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }
}

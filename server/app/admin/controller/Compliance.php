<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\ComplianceService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端小程序审核合规（contracts/admin.yaml）。
 */
class Compliance extends BaseController
{
    public function rulesIndex(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $filters = [
            'keyword'   => $request->get('keyword', ''),
            'rule_type' => $request->get('rule_type', ''),
            'severity'  => $request->get('severity', ''),
            'status'    => $request->get('status', ''),
            'channel'   => $request->get('channel', ''),
        ];
        $data = (new ComplianceService())->ruleList($filters, $page, $pageSize, AdminContext::get());

        return ApiResponse::success($data);
    }

    public function rulesCreate(Request $request): Response
    {
        $data = (new ComplianceService())->ruleCreate($this->jsonBody($request), AdminContext::get());

        return ApiResponse::success($data, 'ok', 201);
    }

    public function rulesShow(Request $request): Response
    {
        $ruleId = $this->intParam($request, 'rule_id');
        $data = (new ComplianceService())->ruleShow($ruleId, AdminContext::get());

        return ApiResponse::success($data);
    }

    public function rulesUpdate(Request $request): Response
    {
        $ruleId = $this->intParam($request, 'rule_id');
        $data = (new ComplianceService())->ruleUpdate($ruleId, $this->jsonBody($request), AdminContext::get());

        return ApiResponse::success($data);
    }

    public function rulesDelete(Request $request): Response
    {
        $ruleId = $this->intParam($request, 'rule_id');
        (new ComplianceService())->ruleDelete($ruleId, AdminContext::get());

        return Response::create('', 'html', 204)->header(['X-Request-Id' => ApiResponse::requestId()]);
    }

    public function scansCreate(Request $request): Response
    {
        $data = (new ComplianceService())->scanCreate($this->jsonBody($request), AdminContext::get());

        return ApiResponse::success($data);
    }

    public function scansIndex(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $filters = [
            'target_type'  => $request->get('target_type', ''),
            'target_id'    => $request->get('target_id', ''),
            'result'       => $request->get('result', ''),
            'trigger_type' => $request->get('trigger_type', ''),
            'channel'      => $request->get('channel', ''),
        ];
        $data = (new ComplianceService())->scanList($filters, $page, $pageSize, AdminContext::get());

        return ApiResponse::success($data);
    }

    public function scansShow(Request $request): Response
    {
        $scanId = $this->intParam($request, 'scan_id');
        $data = (new ComplianceService())->scanShow($scanId, AdminContext::get());

        return ApiResponse::success($data);
    }

    public function overridesCreate(Request $request): Response
    {
        $data = (new ComplianceService())->overrideCreate($this->jsonBody($request), AdminContext::get());

        return ApiResponse::success($data);
    }

    public function rescansCreate(Request $request): Response
    {
        $data = (new ComplianceService())->rescanCreate($this->jsonBody($request), AdminContext::get());

        return ApiResponse::success($data, 'ok', 202);
    }

    public function itemsIndex(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $filters = [
            'target_type' => $request->get('target_type', ''),
            'status'      => $request->get('status', ''),
            'channel'     => $request->get('channel', ''),
            'keyword'     => $request->get('keyword', ''),
        ];
        $data = (new ComplianceService())->itemList($filters, $page, $pageSize, AdminContext::get());

        return ApiResponse::success($data);
    }
}

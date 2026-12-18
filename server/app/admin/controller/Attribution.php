<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\AttributionService;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端流量来源归因报表（contracts/admin.yaml）：
 * - GET /adminapi/reports/attribution/summary
 * - GET /adminapi/reports/attribution/sources
 * - GET /adminapi/reports/attribution/orders
 * 权限统一沿用 report.view；只读报表，按契约不新增审计动作。
 */
class Attribution extends BaseController
{
    public function summary(Request $request): Response
    {
        $data = (new AttributionService())->summary($this->filters($request));

        return ApiResponse::success($data);
    }

    public function sources(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            AttributionService::SOURCE_SORT_WHITELIST,
            'period',
            'desc'
        );
        $data = (new AttributionService())->sourceReport(
            $this->filters($request),
            $page,
            $pageSize,
            $sortField,
            $sortDir
        );

        return ApiResponse::success($data);
    }

    public function orders(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            AttributionService::ORDER_SORT_WHITELIST,
            'order_created_at',
            'desc'
        );
        $data = (new AttributionService())->orderReport(
            $this->filters($request),
            $page,
            $pageSize,
            $sortField,
            $sortDir
        );

        return ApiResponse::success($data);
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request): array
    {
        return [
            'date_from'          => $request->get('date_from', ''),
            'date_to'            => $request->get('date_to', ''),
            'granularity'        => $request->get('granularity', ''),
            'channel'            => $request->get('channel', ''),
            'source_type'        => $request->get('source_type', ''),
            'source'             => $request->get('source', ''),
            'utm_source'         => $request->get('utm_source', ''),
            'utm_medium'         => $request->get('utm_medium', ''),
            'utm_campaign'       => $request->get('utm_campaign', ''),
            'attribution_status' => $request->get('attribution_status', ''),
            'order_id'           => $request->get('order_id', ''),
            'order_no'           => $request->get('order_no', ''),
            'user_id'            => $request->get('user_id', ''),
            'biz_type'           => $request->get('biz_type', ''),
            'order_status'       => $request->get('order_status', ''),
        ];
    }
}

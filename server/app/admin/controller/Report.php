<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\AdReportService;
use app\service\ReportService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Report extends BaseController
{
    public function overview(Request $request): Response
    {
        $data = (new ReportService())->overview(
            $request->get('date_from', ''),
            $request->get('date_to', '')
        );

        return ApiResponse::success($data);
    }

    public function trends(Request $request): Response
    {
        $data = (new ReportService())->trends(
            $request->get('metrics', ''),
            $request->get('granularity', ''),
            $request->get('date_from', ''),
            $request->get('date_to', '')
        );

        return ApiResponse::success($data);
    }

    public function daily(Request $request): Response
    {
        $data = (new ReportService())->dailyReport($request->get('date', ''));

        return ApiResponse::success($data);
    }

    public function export(Request $request): Response
    {
        $context = AdminContext::get();
        $result = (new ReportService())->export(
            $request->get('report', ''),
            $request->get('date_from', ''),
            $request->get('date_to', ''),
            $request->get('status', ''),
            $context
        );

        return Response::create($result['content'], 'html', 200)->header([
            'Content-Type'           => 'text/csv; charset=utf-8',
            'Content-Disposition'    => 'attachment; filename="' . $result['filename'] . '"',
            'Cache-Control'          => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Request-Id'           => ApiResponse::requestId(),
        ]);
    }

    public function dailyExport(Request $request): Response
    {
        $context = AdminContext::get();
        $result = (new ReportService())->dailyExport($request->get('date', ''), $context);

        return Response::create($result['content'], 'html', 200)->header([
            'Content-Type'           => 'text/csv; charset=utf-8',
            'Content-Disposition'    => 'attachment; filename="' . $result['filename'] . '"',
            'Cache-Control'          => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Request-Id'           => ApiResponse::requestId(),
        ]);
    }

    public function adSummary(Request $request): Response
    {
        $data = (new AdReportService())->summary(
            $this->adFilters($request),
            $request->get('granularity', '')
        );

        return ApiResponse::success($data);
    }

    public function adEvents(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            AdReportService::SORT_FIELDS,
            'occurred_at',
            'desc'
        );
        $data = (new AdReportService())->events(
            $this->adFilters($request),
            $page,
            $pageSize,
            $sortField,
            $sortDir
        );

        return ApiResponse::success($data);
    }

    public function adEventExport(Request $request): Response
    {
        $context = AdminContext::get();
        $result = (new AdReportService())->export($this->adFilters($request), $context);

        return Response::create($result['content'], 'html', 200)->header([
            'Content-Type'           => 'text/csv; charset=utf-8',
            'Content-Disposition'    => 'attachment; filename="' . $result['filename'] . '"',
            'Cache-Control'          => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Request-Id'           => ApiResponse::requestId(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function adFilters(Request $request): array
    {
        return [
            'date_from'   => $request->get('date_from', ''),
            'date_to'     => $request->get('date_to', ''),
            'slot'        => $request->get('slot', ''),
            'ad_type'     => $request->get('ad_type', ''),
            'event_type'  => $request->get('event_type', ''),
            'channel'     => $request->get('channel', ''),
            'resource_id' => $request->get('resource_id', ''),
            'user_id'     => $request->get('user_id', ''),
            'visit_id'    => $request->get('visit_id', ''),
            'source_type' => $request->get('source_type', ''),
            'source'      => $request->get('source', ''),
        ];
    }
}

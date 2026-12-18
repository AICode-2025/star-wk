<?php
declare(strict_types=1);

namespace app\admin\controller;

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
}

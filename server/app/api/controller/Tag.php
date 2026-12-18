<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\TagService;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Tag extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->tagSort($request);
        $filters = [
            'keyword' => $request->get('keyword'),
        ];
        $data = (new TagService())->publicList($filters, $page, $pageSize, $sortField, $sortDir);

        return ApiResponse::success($data);
    }
}

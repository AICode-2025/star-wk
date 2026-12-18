<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\PublicResourceService;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Search extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $filters = [
            'keyword'     => $request->get('keyword'),
            'category_id' => $request->get('category_id'),
            'tag_id'      => $request->get('tag_id'),
            'type'        => $request->get('type'),
        ];
        $data = (new PublicResourceService())->search(
            $filters,
            $page,
            $pageSize,
            $this->searchSort($request),
            $this->viewer($request)
        );

        return ApiResponse::success($data);
    }
}

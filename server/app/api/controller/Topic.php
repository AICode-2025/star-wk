<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\ContentVisibilityService;
use app\service\TopicService;
use app\support\ApiResponse;
use app\support\InputValidator;
use think\Request;
use think\Response;

/**
 * C 端专题合集（openapi.yaml，/topics 3 path / 3 op，公开只读）。
 */
class Topic extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $channel = ContentVisibilityService::parseChannelQuery($request->get('channel'));
        $viewer = $this->viewer($request);
        $viewer['query_channel'] = $channel;
        $data = (new TopicService())->publicList(
            ['kind' => $request->get('kind')],
            $page,
            $pageSize,
            $viewer,
            $channel
        );

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $topicId = $this->topicId($request);
        $channel = ContentVisibilityService::parseChannelQuery($request->get('channel'));
        $viewer = $this->viewer($request);
        $viewer['query_channel'] = $channel;
        $data = (new TopicService())->publicDetail($topicId, $viewer, $channel);

        return ApiResponse::success($data);
    }

    public function items(Request $request): Response
    {
        $topicId = $this->topicId($request);
        [$page, $pageSize] = $this->pagination($request);
        $channel = ContentVisibilityService::parseChannelQuery($request->get('channel'));
        $viewer = $this->viewer($request);
        $viewer['query_channel'] = $channel;
        $data = (new TopicService())->publicItems($topicId, $viewer, $channel, $page, $pageSize);

        return ApiResponse::success($data);
    }

    private function topicId(Request $request): int
    {
        $raw = $request->param('topic_id');
        if (is_int($raw)) {
            $id = $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
            $id = (int) trim($raw);
        } else {
            InputValidator::failField('topic_id', 'topic_id 必须为大于等于 1 的整数');
        }
        if ($id <= 0) {
            InputValidator::failField('topic_id', 'topic_id 必须为大于等于 1 的整数');
        }

        return $id;
    }
}

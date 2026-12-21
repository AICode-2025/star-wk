<?php
declare(strict_types=1);

namespace app\job;

use app\service\content\ContentGenerationService;
use think\facade\Log;

/**
 * 内容中台 AI 生成任务队列消费者（QUEUE_CONNECTION=sync 时同步执行）。
 */
class ContentGenerationJob
{
    public function fire($job, $data): void
    {
        $taskId = (int) ($data['task_id'] ?? 0);
        if ($taskId > 0) {
            try {
                (new ContentGenerationService())->executeTask($taskId);
            } catch (\Throwable $e) {
                Log::error(sprintf(
                    'content generation job task=%d failed: %s: %s',
                    $taskId,
                    get_class($e),
                    $e->getMessage()
                ));
            }
        }
        $job->delete();
    }
}

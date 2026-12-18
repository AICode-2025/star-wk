<?php
declare(strict_types=1);

namespace app\job;

use think\facade\Cache;

class ExampleJob
{
    public function fire($job, $data): void
    {
        $markerKey = (string) ($data['marker_key'] ?? 'poc:queue:last');
        Cache::store('file')->set($markerKey, [
            'message' => (string) ($data['message'] ?? 'ok'),
            'time'    => date(DATE_ATOM),
        ], 300);

        $job->delete();
    }
}

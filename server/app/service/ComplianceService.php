<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\ApiResponse;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;
use think\facade\Log;

/**
 * 微信小程序审核合规拦截：
 * - 本地规则库 CRUD（compliance_rule）；
 * - 同步扫描（compliance_scan/compliance_hit）与 content_compliance_state 聚合；
 * - 发布前 sync 检查、warn 超管带理由放行（compliance.override）；
 * - 异步重扫任务（job_type=compliance_rescan，保留旧状态不自动下架）。
 */
class ComplianceService
{
    public const RULE_TYPE_ENUM = [
        'keyword', 'regex', 'category', 'external_link', 'qrcode',
        'induced_share', 'medical_finance', 'other',
    ];
    public const SEVERITY_ENUM = ['hard', 'warn'];
    public const APPLIES_TO_ENUM = ['all', 'resource', 'article'];
    public const MATCH_FIELD_ENUM = ['all', 'title', 'summary', 'content', 'extra', 'url', 'tags'];
    public const CHANNEL_ENUM = ['mp'];
    public const ENGINE_ENUM = ['local'];
    public const STATUS_ENUM = ['active', 'disabled'];
    public const TARGET_TYPE_ENUM = ['resource', 'article'];
    public const SCAN_RESULT_ENUM = ['pass', 'warn', 'block'];
    public const TRIGGER_TYPE_ENUM = ['publish', 'batch_publish', 'manual', 'rescan_rule'];
    public const COMPLIANCE_STATUS_ENUM = ['not_scanned', 'pass', 'warn', 'block', 'overridden'];
    public const JOB_TYPE = 'compliance_rescan';
    public const JOB_STATUS_ENUM = ['pending', 'running', 'success', 'partial_failed', 'failed', 'cancelled'];
    public const ITEM_STATUS_ENUM = ['pending', 'running', 'success', 'failed', 'skipped'];
    public const MAX_RETRY = 3;
    public const ERROR_CODE_HARD = 42213;
    public const ERROR_CODE_WARN = 42214;

    private const BUILTIN_TOKENS = [
        'qrcode'          => ['二维码', '小程序码', '扫码', 'qrcode', 'qr code'],
        'induced_share'   => ['分享给好友', '分享朋友圈', '转发朋友圈', '邀请好友', '集赞', '助力', '分享后', '转发后', '点击分享', '朋友圈', '微信群', '拉群', '关注公众号'],
        'medical_finance' => ['治疗', '治愈', '根治', '疗效', '神药', '包治', '无副作用', '保本', '稳赚', '高收益', '零风险', '保收益', '年化收益', '必赚', '涨停', '贷款秒批', '包过', '降血糖', '降压'],
        'category'        => ['医疗', '药品', '保健品', '金融', '贷款', '理财', '股票', '基金', '投资', '彩票', '博彩', '香烟', '电子烟'],
    ];

    // ============================================================
    // 1. 规则 CRUD
    // ============================================================

    public function ruleList(array $filters, int $page, int $pageSize, array $context): array
    {
        $this->assertPermission($context, 'compliance.view');
        $query = Db::table('compliance_rule');
        $keyword = $filters['keyword'] ?? '';
        if (!is_string($keyword)) {
            InputValidator::failField('keyword', 'keyword 必须为字符串');
        }
        $keyword = trim($keyword);
        if ($keyword !== '') {
            $like = '%' . $keyword . '%';
            $query->where(function ($q) use ($like) {
                $q->where('code', 'like', $like)->whereOr('name', 'like', $like);
            });
        }
        foreach (['rule_type' => self::RULE_TYPE_ENUM, 'severity' => self::SEVERITY_ENUM, 'channel' => self::CHANNEL_ENUM] as $field => $allowed) {
            $value = $filters[$field] ?? '';
            if ($value !== null && $value !== '') {
                $query->where($field, InputValidator::enumValue($field, $value, $allowed));
            }
        }
        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::statusToInt($status));
        }
        $total = (int) $query->count();
        $rows = $query->order('rule_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => array_map([$this, 'formatRule'], $rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function ruleShow(int $ruleId, array $context): array
    {
        $this->assertPermission($context, 'compliance.view');

        return $this->formatRule($this->findRuleOrFail($ruleId));
    }

    public function ruleCreate(array $data, array $context): array
    {
        $this->assertPermission($context, 'compliance.manage');
        $actorId = $this->adminIdOf($context);
        $code = InputValidator::requireString($data, 'code', 64);
        if (preg_match('/^[a-z][a-z0-9_]*$/', $code) !== 1) {
            InputValidator::failField('code', 'code 格式非法（小写字母/数字/下划线）');
        }
        $name = InputValidator::requireString($data, 'name', 128);
        $ruleType = InputValidator::requireEnum($data, 'rule_type', self::RULE_TYPE_ENUM);
        $severity = InputValidator::requireEnum($data, 'severity', self::SEVERITY_ENUM);
        $appliesTo = InputValidator::optionalEnum($data, 'applies_to', self::APPLIES_TO_ENUM, 'all');
        $matchField = InputValidator::optionalEnum($data, 'match_field', self::MATCH_FIELD_ENUM, 'all');
        $pattern = $this->nullablePattern($data);
        $params = array_key_exists('params', $data) && $data['params'] !== null
            ? InputValidator::jsonObject($data, 'params')
            : null;
        $channel = InputValidator::optionalEnum($data, 'channel', self::CHANNEL_ENUM, 'mp');
        $engine = InputValidator::optionalEnum($data, 'engine', self::ENGINE_ENUM, 'local');
        $status = InputValidator::statusToInt($data['status'] ?? null);
        $description = InputValidator::optionalString($data, 'description', 500, true, '') ?? '';

        if ($ruleType === 'regex' && $pattern !== null && $pattern !== '') {
            $this->assertRegexValid($pattern);
        }
        if (Db::table('compliance_rule')->where('code', $code)->find() !== null) {
            throw new BusinessException(409, 40901, '规则编码已存在');
        }

        $now = date('Y-m-d H:i:s');
        try {
            $ruleId = (int) Db::table('compliance_rule')->insertGetId([
                'code'        => $code,
                'name'        => $name,
                'rule_type'   => $ruleType,
                'severity'    => $severity,
                'applies_to'  => (string) $appliesTo,
                'match_field' => (string) $matchField,
                'pattern'     => $pattern,
                'params'      => $params === null ? null : $this->encodeJson($params),
                'channel'     => (string) $channel,
                'engine'      => (string) $engine,
                'status'      => $status,
                'version'     => 1,
                'description' => $description,
                'created_by'  => $actorId,
                'updated_by'  => $actorId,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
        } catch (\Throwable $e) {
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '规则编码已存在');
            }
            throw $e;
        }
        if ($ruleId <= 0) {
            throw new \RuntimeException('create compliance rule failed');
        }
        $row = $this->findRuleOrFail($ruleId);
        $formatted = $this->formatRule($row);
        (new AuditService())->write($actorId, 'compliance.rule_create', 'compliance_rule', (string) $ruleId, null, $formatted);

        return $formatted;
    }

    public function ruleUpdate(int $ruleId, array $data, array $context): array
    {
        $this->assertPermission($context, 'compliance.manage');
        $actorId = $this->adminIdOf($context);
        $row = $this->findRuleOrFail($ruleId);
        $before = $this->formatRule($row);

        if (array_key_exists('code', $data) && (string) $data['code'] !== (string) $row['code']) {
            InputValidator::failField('code', 'code 创建后不可变更');
        }
        if (array_key_exists('engine', $data) && (string) $data['engine'] !== (string) $row['engine']) {
            InputValidator::failField('engine', 'engine 不可更新');
        }
        if (array_key_exists('version', $data) && (int) $data['version'] !== (int) $row['version']) {
            InputValidator::failField('version', 'version 不可更新');
        }

        $updates = [];
        if (array_key_exists('name', $data)) {
            $updates['name'] = InputValidator::requireString($data, 'name', 128);
        }
        if (array_key_exists('rule_type', $data)) {
            $updates['rule_type'] = InputValidator::requireEnum($data, 'rule_type', self::RULE_TYPE_ENUM);
        }
        if (array_key_exists('severity', $data)) {
            $updates['severity'] = InputValidator::requireEnum($data, 'severity', self::SEVERITY_ENUM);
        }
        if (array_key_exists('applies_to', $data)) {
            $updates['applies_to'] = InputValidator::requireEnum($data, 'applies_to', self::APPLIES_TO_ENUM);
        }
        if (array_key_exists('match_field', $data)) {
            $updates['match_field'] = InputValidator::requireEnum($data, 'match_field', self::MATCH_FIELD_ENUM);
        }
        if (array_key_exists('pattern', $data)) {
            $updates['pattern'] = $this->nullablePattern($data);
        }
        if (array_key_exists('params', $data)) {
            $params = $data['params'] === null ? null : InputValidator::jsonObject($data, 'params');
            $updates['params'] = $params === null ? null : $this->encodeJson($params);
        }
        if (array_key_exists('channel', $data)) {
            $updates['channel'] = InputValidator::requireEnum($data, 'channel', self::CHANNEL_ENUM);
        }
        if (array_key_exists('status', $data)) {
            $updates['status'] = InputValidator::statusToInt($data['status']);
        }
        if (array_key_exists('description', $data)) {
            $updates['description'] = InputValidator::optionalString($data, 'description', 500, true, '') ?? '';
        }

        if ($updates === []) {
            throw new BusinessException(422, 40001, '没有可更新字段');
        }
        $effectiveType = (string) ($updates['rule_type'] ?? $row['rule_type']);
        $effectivePattern = array_key_exists('pattern', $updates) ? $updates['pattern'] : $row['pattern'];
        if ($effectiveType === 'regex' && is_string($effectivePattern) && $effectivePattern !== '') {
            $this->assertRegexValid($effectivePattern);
        }

        $updates['version'] = (int) $row['version'] + 1;
        $updates['updated_by'] = $actorId;
        $updates['updated_at'] = date('Y-m-d H:i:s');
        Db::table('compliance_rule')->where('rule_id', $ruleId)->update($updates);

        $after = $this->formatRule($this->findRuleOrFail($ruleId));
        (new AuditService())->write($actorId, 'compliance.rule_update', 'compliance_rule', (string) $ruleId, $before, $after);

        return $after;
    }

    public function ruleDelete(int $ruleId, array $context): void
    {
        $this->assertPermission($context, 'compliance.manage');
        $actorId = $this->adminIdOf($context);
        $row = $this->findRuleOrFail($ruleId);
        $before = $this->formatRule($row);
        $now = date('Y-m-d H:i:s');
        Db::table('compliance_rule')->where('rule_id', $ruleId)->update([
            'status'     => 0,
            'updated_by' => $actorId,
            'updated_at' => $now,
        ]);
        $after = $this->formatRule($this->findRuleOrFail($ruleId));
        (new AuditService())->write($actorId, 'compliance.rule_delete', 'compliance_rule', (string) $ruleId, $before, $after);
    }

    // ============================================================
    // 2. 手动扫描 / 扫描记录
    // ============================================================

    public function scanCreate(array $data, array $context): array
    {
        $this->assertPermission($context, 'compliance.manage');
        $targetType = InputValidator::requireEnum($data, 'target_type', self::TARGET_TYPE_ENUM);
        if (!array_key_exists('target_id', $data) || $data['target_id'] === null) {
            InputValidator::failField('target_id', 'target_id 必填');
        }
        $targetId = InputValidator::intValue('target_id', $data['target_id'], 1);
        $channel = InputValidator::optionalEnum($data, 'channel', self::CHANNEL_ENUM, 'mp');
        $actorId = $this->adminIdOf($context);
        $result = $this->scanTarget($targetType, $targetId, [
            'trigger_type' => 'manual',
            'channel'      => (string) $channel,
            'operator_id'  => $actorId,
            'request_id'   => ApiResponse::requestId(),
        ]);
        $detail = $this->scanDetail((int) $result['scan']['scan_id']);
        (new AuditService())->write(
            $actorId,
            'compliance.scan',
            'compliance_scan',
            (string) $result['scan']['scan_id'],
            null,
            $this->auditScanPayload($detail)
        );

        return $detail;
    }

    public function scanList(array $filters, int $page, int $pageSize, array $context): array
    {
        $this->assertPermission($context, 'compliance.view');
        $query = Db::table('compliance_scan');
        foreach ([
            'target_type'  => self::TARGET_TYPE_ENUM,
            'result'       => self::SCAN_RESULT_ENUM,
            'trigger_type' => self::TRIGGER_TYPE_ENUM,
            'channel'      => self::CHANNEL_ENUM,
        ] as $field => $allowed) {
            $value = $filters[$field] ?? '';
            if ($value !== null && $value !== '') {
                $query->where($field, InputValidator::enumValue($field, $value, $allowed));
            }
        }
        $targetId = $filters['target_id'] ?? '';
        if ($targetId !== null && $targetId !== '') {
            $query->where('target_id', InputValidator::intValue('target_id', $targetId, 1));
        }
        $total = (int) $query->count();
        $rows = $query->order('scan_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => array_map([$this, 'formatScan'], $rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function scanShow(int $scanId, array $context): array
    {
        $this->assertPermission($context, 'compliance.view');

        return $this->scanDetail($scanId);
    }

    private function scanDetail(int $scanId): array
    {
        $scan = Db::table('compliance_scan')->where('scan_id', $scanId)->find();
        if ($scan === null) {
            throw new BusinessException(404, 40401, '扫描记录不存在');
        }
        $hits = Db::table('compliance_hit')
            ->where('scan_id', $scanId)
            ->order('hit_id', 'asc')
            ->select()
            ->toArray();
        $out = $this->formatScan($scan);
        $out['hits'] = array_map([$this, 'formatHit'], $hits);

        return $out;
    }

    // ============================================================
    // 3. 灰区放行 / 状态列表
    // ============================================================

    public function overrideCreate(array $data, array $context): array
    {
        $this->assertPermission($context, 'compliance.override');
        $targetType = InputValidator::requireEnum($data, 'target_type', self::TARGET_TYPE_ENUM);
        if (!array_key_exists('target_id', $data) || $data['target_id'] === null) {
            InputValidator::failField('target_id', 'target_id 必填');
        }
        $targetId = InputValidator::intValue('target_id', $data['target_id'], 1);
        $channel = InputValidator::optionalEnum($data, 'channel', self::CHANNEL_ENUM, 'mp');
        $reason = $this->requireOverrideReason($data);
        if (!array_key_exists('confirm', $data) || $data['confirm'] !== true) {
            InputValidator::failField('confirm', 'confirm 必须为 true');
        }
        $latestScanId = null;
        if (array_key_exists('latest_scan_id', $data) && $data['latest_scan_id'] !== null) {
            $latestScanId = InputValidator::intValue('latest_scan_id', $data['latest_scan_id'], 1);
        }
        if ($this->loadTargetFields($targetType, $targetId) === null) {
            throw new BusinessException(404, 40401, '目标内容不存在');
        }
        $state = Db::table('content_compliance_state')
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->where('channel', $channel)
            ->find();
        if ($state === null || (string) $state['status'] !== 'warn') {
            throw new BusinessException(409, 40902, '当前状态不允许放行');
        }
        if ($latestScanId !== null && (int) ($state['latest_scan_id'] ?? 0) !== $latestScanId) {
            throw new BusinessException(409, 40902, '扫描结果已变化，请刷新后重试');
        }
        $actorId = $this->adminIdOf($context);
        $updated = $this->applyOverride($state, $reason, $actorId, $targetType, $targetId, $channel);

        return (new ContentVisibilityService())->formatComplianceState($updated);
    }

    public function itemList(array $filters, int $page, int $pageSize, array $context): array
    {
        $this->assertPermission($context, 'compliance.view');
        $query = Db::table('content_compliance_state');
        foreach ([
            'target_type' => self::TARGET_TYPE_ENUM,
            'status'      => self::COMPLIANCE_STATUS_ENUM,
            'channel'     => self::CHANNEL_ENUM,
        ] as $field => $allowed) {
            $value = $filters[$field] ?? '';
            if ($value !== null && $value !== '') {
                $query->where($field, InputValidator::enumValue($field, $value, $allowed));
            }
        }
        $keyword = $filters['keyword'] ?? '';
        if (!is_string($keyword)) {
            InputValidator::failField('keyword', 'keyword 必须为字符串');
        }
        $keyword = trim($keyword);
        if ($keyword !== '') {
            $like = '%' . $keyword . '%';
            if (preg_match('/^\d+$/', $keyword) === 1) {
                $id = (int) $keyword;
                $query->where(function ($q) use ($id, $like) {
                    $q->where('target_id', $id)->whereOr('reason', 'like', $like);
                });
            } else {
                $query->where('reason', 'like', $like);
            }
        }
        $total = (int) $query->count();
        $rows = $query->order('updated_at', 'desc')
            ->order('target_type', 'asc')
            ->order('target_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();
        $visibility = new ContentVisibilityService();

        return [
            'list'      => array_map([$visibility, 'formatComplianceState'], $rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    // ============================================================
    // 4. 核心同步扫描与发布检查
    // ============================================================

    /**
     * 同步扫描目标内容并写 compliance_scan/compliance_hit/content_compliance_state。
     *
     * @return array{scan: array<string, mixed>, hits: array<int, array<string, mixed>>, state: array<string, mixed>, rule_version: int}
     */
    public function scanTarget(string $targetType, int $targetId, array $options = []): array
    {
        if (!in_array($targetType, self::TARGET_TYPE_ENUM, true)) {
            InputValidator::failField('target_type', 'target_type 枚举值非法', 40002);
        }
        $triggerType = (string) ($options['trigger_type'] ?? 'manual');
        if (!in_array($triggerType, self::TRIGGER_TYPE_ENUM, true)) {
            InputValidator::failField('trigger_type', 'trigger_type 枚举值非法', 40002);
        }
        $channel = (string) ($options['channel'] ?? 'mp');
        if (!in_array($channel, self::CHANNEL_ENUM, true)) {
            InputValidator::failField('channel', 'channel 枚举值非法', 40002);
        }
        $operatorId = (int) ($options['operator_id'] ?? 0);
        $requestId = (string) ($options['request_id'] ?? ApiResponse::requestId());

        $fields = $this->loadTargetFields($targetType, $targetId);
        if ($fields === null) {
            throw new BusinessException(404, 40401, '目标内容不存在');
        }

        $rules = Db::table('compliance_rule')
            ->where('channel', $channel)
            ->where('engine', 'local')
            ->where('status', 1)
            ->order('rule_id', 'asc')
            ->select()
            ->toArray();
        $ruleVersion = 0;
        foreach ($rules as $rule) {
            $ruleVersion = max($ruleVersion, (int) $rule['version']);
        }

        $hits = [];
        foreach ($rules as $rule) {
            $appliesTo = (string) ($rule['applies_to'] ?? 'all');
            if ($appliesTo !== 'all' && $appliesTo !== $targetType) {
                continue;
            }
            $matched = $this->matchRule($rule, $fields);
            if ($matched === null) {
                continue;
            }
            $hits[] = [
                'rule_id'         => (int) $rule['rule_id'],
                'rule_code'       => (string) $rule['code'],
                'rule_type'       => (string) $rule['rule_type'],
                'severity'        => (string) $rule['severity'],
                'field_name'      => mb_substr((string) $matched['field'], 0, 32),
                'matched_snippet' => mb_substr((string) $matched['snippet'], 0, 500),
            ];
        }
        $hardCount = 0;
        $warnCount = 0;
        foreach ($hits as $hit) {
            if ($hit['severity'] === 'hard') {
                $hardCount++;
            } else {
                $warnCount++;
            }
        }
        $result = $hardCount > 0 ? 'block' : ($warnCount > 0 ? 'warn' : 'pass');
        $reason = $this->buildReason($hits);
        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            $scanId = (int) Db::table('compliance_scan')->insertGetId([
                'target_type'    => $targetType,
                'target_id'      => $targetId,
                'channel'        => $channel,
                'trigger_type'   => $triggerType,
                'engine'         => 'local',
                'rule_version'   => $ruleVersion,
                'result'         => $result,
                'hard_hit_count' => $hardCount,
                'warn_hit_count' => $warnCount,
                'operator_id'    => $operatorId,
                'request_id'     => mb_substr($requestId, 0, 64),
                'scanned_at'     => $now,
                'created_at'     => $now,
            ]);
            if ($scanId <= 0) {
                throw new \RuntimeException('create compliance scan failed');
            }
            foreach ($hits as $hit) {
                Db::table('compliance_hit')->insert([
                    'scan_id'         => $scanId,
                    'target_type'     => $targetType,
                    'target_id'       => $targetId,
                    'rule_id'         => $hit['rule_id'],
                    'rule_code'       => mb_substr($hit['rule_code'], 0, 64),
                    'rule_type'       => $hit['rule_type'],
                    'severity'        => $hit['severity'],
                    'field_name'      => $hit['field_name'],
                    'matched_snippet' => $hit['matched_snippet'],
                    'created_at'      => $now,
                ]);
            }
            $stateRow = Db::table('content_compliance_state')
                ->where('target_type', $targetType)
                ->where('target_id', $targetId)
                ->where('channel', $channel)
                ->find();
            $stateData = [
                'status'          => $result,
                'reason'          => $reason,
                'latest_scan_id'  => $scanId,
                'rule_version'    => $ruleVersion,
                'hit_count'       => count($hits),
                'overridden_by'   => 0,
                'override_reason' => '',
                'overridden_at'   => null,
                'updated_at'      => $now,
            ];
            if ($stateRow === null) {
                Db::table('content_compliance_state')->insert(array_merge([
                    'target_type' => $targetType,
                    'target_id'   => $targetId,
                    'channel'     => $channel,
                    'created_at'  => $now,
                ], $stateData));
            } else {
                Db::table('content_compliance_state')
                    ->where('target_type', $targetType)
                    ->where('target_id', $targetId)
                    ->where('channel', $channel)
                    ->update($stateData);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $stateRow = Db::table('content_compliance_state')
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->where('channel', $channel)
            ->find();
        $detail = $this->scanDetail($scanId);

        return [
            'scan'         => $this->formatScan(Db::table('compliance_scan')->where('scan_id', $scanId)->find() ?? []),
            'hits'         => $detail['hits'],
            'state'        => is_array($stateRow) ? $stateRow : [],
            'rule_version' => $ruleVersion,
        ];
    }

    /**
     * 发布前同步检查：hard 不可放行；warn 由具备 compliance.override 且带合法理由的操作人放行。
     *
     * @return array{blocked: bool, error_code: ?int, scan: array, hits: array, compliance: array, block_data: ?array}
     */
    public function checkForPublish(
        string $targetType,
        int $targetId,
        string $triggerType,
        array $context,
        ?string $overrideReason
    ): array {
        $actorId = $this->adminIdOf($context);
        $scanResult = $this->scanTarget($targetType, $targetId, [
            'trigger_type' => $triggerType,
            'channel'      => 'mp',
            'operator_id'  => $actorId,
            'request_id'   => ApiResponse::requestId(),
        ]);
        $scan = $scanResult['scan'];
        $hits = $scanResult['hits'];
        $state = $scanResult['state'];
        $result = (string) $scan['result'];
        $blocked = false;
        $errorCode = null;

        if ($result === 'warn' && $overrideReason !== null) {
            if ((new RbacService())->hasPermission($context, 'compliance.override')) {
                $updated = $this->applyOverride($state, $overrideReason, $actorId, $targetType, $targetId, 'mp');
                $state = $updated;
                $result = 'overridden';
            } else {
                $blocked = true;
                $errorCode = self::ERROR_CODE_WARN;
            }
        } elseif ($result === 'warn') {
            $blocked = true;
            $errorCode = self::ERROR_CODE_WARN;
        } elseif ($result === 'block') {
            $blocked = true;
            $errorCode = self::ERROR_CODE_HARD;
        }

        $visibility = new ContentVisibilityService();
        $compliance = $visibility->formatComplianceSummary($state);
        $blockData = null;
        if ($blocked) {
            $blockData = [
                'scan_id'    => (int) $scan['scan_id'],
                'result'     => $result === 'overridden' ? 'warn' : $result,
                'error_code' => (int) $errorCode,
                'reason'     => $compliance['reason'],
                'hits'       => $hits,
            ];
        }

        return [
            'blocked'    => $blocked,
            'error_code' => $errorCode,
            'scan'       => $scan,
            'hits'       => $hits,
            'compliance' => $compliance,
            'state'      => $state,
            'block_data' => $blockData,
        ];
    }

    private function applyOverride(
        array $state,
        string $reason,
        int $actorId,
        string $targetType,
        int $targetId,
        string $channel
    ): array {
        $before = (new ContentVisibilityService())->formatComplianceState($state);
        $now = date('Y-m-d H:i:s');
        Db::table('content_compliance_state')
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->where('channel', $channel)
            ->update([
                'status'          => 'overridden',
                'overridden_by'   => $actorId,
                'override_reason' => $reason,
                'overridden_at'   => $now,
                'updated_at'      => $now,
            ]);
        $afterRow = Db::table('content_compliance_state')
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->where('channel', $channel)
            ->find();
        if ($afterRow === null) {
            throw new BusinessException(404, 40401, '合规状态不存在');
        }
        $after = (new ContentVisibilityService())->formatComplianceState($afterRow);
        $auditAfter = $after;
        $auditAfter['reason'] = $reason;
        (new AuditService())->write(
            $actorId,
            'compliance.override',
            'content_compliance_state',
            "{$targetType}:{$targetId}:{$channel}",
            $before,
            $auditAfter
        );

        return $afterRow;
    }

    private function requireOverrideReason(array $data): string
    {
        if (!array_key_exists('reason', $data) || !is_string($data['reason'])) {
            InputValidator::failField('reason', 'reason 必填且为 4-500 字符');
        }
        $reason = trim($data['reason']);
        $len = mb_strlen($reason);
        if ($len < 4 || $len > 500) {
            InputValidator::failField('reason', 'reason 必填且为 4-500 字符');
        }

        return $reason;
    }

    // ============================================================
    // 5. 规则引擎（本地）
    // ============================================================

    /**
     * @return array<string, string>|null
     */
    private function loadTargetFields(string $targetType, int $targetId): ?array
    {
        if ($targetType === 'resource') {
            $row = Db::table('resource')->where('resource_id', $targetId)->find();
            if ($row === null) {
                return null;
            }
            $extra = $this->decodeJson($row['extra'] ?? null);
            $metadata = $this->decodeJson($row['metadata'] ?? null);
            $extraText = $extra === null ? '' : (string) json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $metaText = $metadata === null ? '' : (string) json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $tagNames = Db::query(
                'SELECT t.name FROM `resource_tag_rel` rtr INNER JOIN `resource_tag` t ON t.tag_id = rtr.tag_id WHERE rtr.resource_id = ?',
                [$targetId]
            );
            $tags = implode("\n", array_map(static fn ($r) => (string) ($r['name'] ?? ''), $tagNames));
            $url = is_array($extra) && isset($extra['link_url']) && is_string($extra['link_url']) ? $extra['link_url'] : '';
            $summaryParts = array_filter([
                trim((string) ($row['subtitle'] ?? '')),
                trim((string) ($row['summary'] ?? '')),
            ], static fn ($v) => $v !== '');

            return [
                'title'   => (string) ($row['title'] ?? ''),
                'summary' => implode("\n", $summaryParts),
                'content' => implode("\n", array_filter([implode("\n", $summaryParts), $extraText, $metaText], static fn ($v) => $v !== '')),
                'extra'   => $extraText,
                'url'     => $url,
                'tags'    => $tags,
            ];
        }

        $row = Db::table('article')->where('article_id', $targetId)->find();
        if ($row === null) {
            return null;
        }
        $tags = $this->decodeJson($row['tags'] ?? null);
        $tagsText = is_array($tags) ? implode("\n", array_map('strval', $tags)) : '';
        $contentMd = (string) ($row['content_md'] ?? '');
        $contentHtml = trim(strip_tags((string) ($row['content_html'] ?? '')));

        return [
            'title'   => (string) ($row['title'] ?? ''),
            'summary' => (string) ($row['summary'] ?? ''),
            'content' => trim($contentMd . "\n" . $contentHtml),
            'extra'   => '',
            'url'     => '',
            'tags'    => $tagsText,
        ];
    }

    /**
     * @param array<string, string> $fields
     * @return array{field: string, snippet: string}|null
     */
    private function matchRule(array $rule, array $fields): ?array
    {
        $matchField = (string) ($rule['match_field'] ?? 'all');
        if ($matchField !== 'all' && array_key_exists($matchField, $fields)) {
            $candidates = [$matchField => $fields[$matchField]];
        } else {
            $candidates = $fields;
        }
        foreach ($candidates as $field => $text) {
            if (!is_string($text) || trim($text) === '') {
                continue;
            }
            $snippet = $this->matchOnText($rule, $text, $field);
            if ($snippet !== null) {
                return ['field' => $field, 'snippet' => $snippet];
            }
        }

        return null;
    }

    private function matchOnText(array $rule, string $text, string $field): ?string
    {
        $ruleType = (string) ($rule['rule_type'] ?? 'other');
        $pattern = isset($rule['pattern']) && $rule['pattern'] !== null ? (string) $rule['pattern'] : '';
        $params = $this->decodeJson($rule['params'] ?? null) ?? [];

        if ($ruleType === 'regex') {
            if (trim($pattern) === '') {
                return null;
            }
            $flags = isset($params['flags']) && is_string($params['flags']) ? $params['flags'] : '';
            $flags = preg_replace('/[^imsxu]/', '', $flags) ?? '';
            $delimiter = '~';
            $regex = $delimiter . str_replace($delimiter, '\\' . $delimiter, $pattern) . $delimiter . $flags . ($flags === '' || !str_contains($flags, 'u') ? 'u' : '');
            $matched = [];
            if (@preg_match($regex, $text, $matched) === 1) {
                $snippet = $matched[0] ?? '';
                if ($snippet !== '') {
                    return mb_substr($snippet, 0, 500);
                }
            }

            return null;
        }

        if ($ruleType === 'external_link') {
            return $this->matchExternalLink($pattern, $params, $text, $field);
        }

        $tokens = $this->tokensOf($pattern, $params, $ruleType);
        if ($tokens === []) {
            return null;
        }
        foreach ($tokens as $token) {
            $pos = mb_stripos($text, $token, 0, 'UTF-8');
            if ($pos !== false) {
                $start = max(0, $pos - 30);
                $snippet = mb_substr($text, $start, 200, 'UTF-8');

                return $snippet !== '' ? $snippet : $token;
            }
        }

        return null;
    }

    private function matchExternalLink(string $pattern, array $params, string $text, string $field): ?string
    {
        $tokens = $this->tokensOf($pattern, $params, 'external_link');
        $urls = [];
        if (preg_match_all('~https?://[^\s"\'<>，。；;]+~iu', $text, $m) > 0) {
            $urls = $m[0];
        }
        if ($field === 'url' && trim($text) !== '' && $urls === []) {
            $urls[] = trim($text);
        }
        if ($tokens === []) {
            return $urls !== [] ? mb_substr((string) $urls[0], 0, 500) : null;
        }
        foreach ($tokens as $token) {
            foreach ($urls as $url) {
                if (mb_stripos($url, $token, 0, 'UTF-8') !== false) {
                    return mb_substr($url, 0, 500);
                }
            }
            $pos = mb_stripos($text, $token, 0, 'UTF-8');
            if ($pos !== false) {
                $start = max(0, $pos - 30);

                return mb_substr($text, $start, 200, 'UTF-8');
            }
        }

        return null;
    }

    /**
     * @return string[]
     */
    private function tokensOf(string $pattern, array $params, string $ruleType): array
    {
        $tokens = [];
        $pattern = trim($pattern);
        if ($pattern !== '') {
            $decoded = null;
            if (str_starts_with($pattern, '[')) {
                $decoded = json_decode($pattern, true);
            }
            if (is_array($decoded)) {
                foreach ($decoded as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $tokens[] = trim($item);
                    }
                }
            } else {
                foreach (preg_split('/[\r\n,，|]+/u', $pattern) ?: [] as $item) {
                    $item = trim($item);
                    if ($item !== '') {
                        $tokens[] = $item;
                    }
                }
            }
        }
        foreach (['keywords', 'phrases', 'domains', 'categories', 'terms'] as $key) {
            if (!isset($params[$key])) {
                continue;
            }
            $value = $params[$key];
            if (is_string($value)) {
                $value = preg_split('/[\r\n,，|]+/u', $value) ?: [];
            }
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $tokens[] = trim($item);
                    }
                }
            }
        }
        if ($tokens === [] && isset(self::BUILTIN_TOKENS[$ruleType])) {
            $tokens = self::BUILTIN_TOKENS[$ruleType];
        }

        return array_values(array_unique($tokens));
    }

    private function buildReason(array $hits): string
    {
        if ($hits === []) {
            return '';
        }
        $parts = [];
        foreach ($hits as $hit) {
            $parts[] = $hit['severity'] . ':' . $hit['rule_code'];
        }

        return mb_substr(implode('; ', array_values(array_unique($parts))), 0, 500);
    }

    // ============================================================
    // 6. 异步重扫任务
    // ============================================================

    public function rescanCreate(array $data, array $context): array
    {
        $this->assertPermission($context, 'compliance.manage');
        if (!array_key_exists('confirm', $data) || $data['confirm'] !== true) {
            InputValidator::failField('confirm', 'confirm 必须为 true');
        }
        $channel = InputValidator::optionalEnum($data, 'channel', self::CHANNEL_ENUM, 'mp');
        $targetTypes = ['resource', 'article'];
        if (array_key_exists('target_types', $data) && $data['target_types'] !== null) {
            $raw = $data['target_types'];
            if (!is_array($raw) || $raw === [] || !array_is_list($raw)) {
                InputValidator::failField('target_types', 'target_types 必须为非空数组');
            }
            $targetTypes = [];
            foreach ($raw as $item) {
                $value = InputValidator::enumValue('target_types', $item, self::TARGET_TYPE_ENUM);
                if (in_array($value, $targetTypes, true)) {
                    InputValidator::failField('target_types', 'target_types 不能重复');
                }
                $targetTypes[] = $value;
            }
        }
        $actorId = $this->adminIdOf($context);
        $now = date('Y-m-d H:i:s');
        $targets = [];
        if (in_array('resource', $targetTypes, true)) {
            foreach (Db::table('resource')->where('status', 'published')->order('resource_id', 'asc')->column('resource_id') as $id) {
                $targets[] = ['resource', (int) $id];
            }
        }
        if (in_array('article', $targetTypes, true)) {
            foreach (Db::table('article')->where('status', 'published')->order('article_id', 'asc')->column('article_id') as $id) {
                $targets[] = ['article', (int) $id];
            }
        }
        $total = count($targets);
        $params = ['target_types' => $targetTypes, 'channel' => (string) $channel];

        Db::startTrans();
        try {
            $jobId = (int) Db::table('job')->insertGetId([
                'job_type'      => self::JOB_TYPE,
                'status'        => $total > 0 ? 'pending' : 'success',
                'total_count'   => $total,
                'success_count' => 0,
                'failed_count'  => 0,
                'params'        => $this->encodeJson($params),
                'created_by'    => $actorId,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
            if ($jobId <= 0) {
                throw new \RuntimeException('create compliance rescan job failed');
            }
            foreach ($targets as [$tType, $tId]) {
                Db::table('job_item')->insert([
                    'job_id'        => $jobId,
                    'target_type'   => $tType,
                    'target_key'    => $tType . ':' . $tId,
                    'resource_id'   => $tType === 'resource' ? $tId : 0,
                    'status'        => 'pending',
                    'retry_count'   => 0,
                    'error_code'    => null,
                    'error_message' => '',
                    'before_value'  => $this->encodeJson(['target_type' => $tType, 'target_id' => $tId]),
                    'after_value'   => null,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ]);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $job = Db::table('job')->where('job_id', $jobId)->find();
        (new AuditService())->write($actorId, 'compliance.rescan', 'job', (string) $jobId, null, [
            'job_id'       => $jobId,
            'job_type'     => self::JOB_TYPE,
            'status'       => (string) $job['status'],
            'target_types' => $targetTypes,
            'channel'      => (string) $channel,
            'total_count'  => $total,
        ]);

        return [
            'job_id'       => $jobId,
            'job_type'     => self::JOB_TYPE,
            'status'       => (string) $job['status'],
            'channel'      => (string) $channel,
            'target_types' => $targetTypes,
        ];
    }

    public function rescanExecuteJob(int $jobId, array $context = []): array
    {
        $job = $this->findRescanJobOrFail($jobId);
        if ((string) $job['status'] !== 'pending') {
            return $this->formatRescanJob($job);
        }
        $now = date('Y-m-d H:i:s');
        $claimed = Db::table('job')
            ->where('job_id', $jobId)
            ->where('status', 'pending')
            ->where('job_type', self::JOB_TYPE)
            ->update(['status' => 'running', 'updated_at' => $now]);
        if ((int) $claimed === 0) {
            return $this->formatRescanJob($this->findRescanJobOrFail($jobId));
        }
        $items = Db::table('job_item')->where('job_id', $jobId)->order('item_id', 'asc')->select()->toArray();
        $actorId = $context !== [] ? $this->adminIdOf($context) : (int) ($job['created_by'] ?? 0);
        foreach ($items as $item) {
            if ((string) $item['status'] !== 'pending') {
                continue;
            }
            $this->executeRescanItem($job, $item, $actorId);
        }
        $updated = $this->recalcRescanJob($jobId);

        return $this->formatRescanJob($updated);
    }

    public function rescanRunPending(int $limit = 10): array
    {
        $limit = max(1, min(100, $limit));
        $jobIds = Db::table('job')
            ->where('job_type', self::JOB_TYPE)
            ->where('status', 'pending')
            ->order('job_id', 'asc')
            ->limit($limit)
            ->column('job_id');
        $processed = 0;
        $failed = [];
        foreach ($jobIds as $id) {
            $jobId = (int) $id;
            try {
                $this->rescanExecuteJob($jobId);
                $processed++;
            } catch (\Throwable $e) {
                $failed[$jobId] = $e->getMessage();
                Log::error(sprintf('compliance rescan job failed: job_id=%d %s', $jobId, $e->getMessage()));
            }
        }

        return ['processed' => $processed, 'failed' => $failed];
    }

    public function rescanRetryFailed(int $jobId, array $context): array
    {
        $this->assertPermission($context, 'compliance.manage');
        $job = $this->findRescanJobOrFail($jobId);
        if (!in_array((string) $job['status'], ['failed', 'partial_failed'], true)) {
            throw new BusinessException(409, 40902, '仅 failed/partial_failed 状态任务可重试');
        }
        $failedItems = Db::table('job_item')
            ->where('job_id', $jobId)
            ->where('status', 'failed')
            ->order('item_id', 'asc')
            ->select()
            ->toArray();
        if ($failedItems === []) {
            throw new BusinessException(409, 40902, '无失败项可重试');
        }
        foreach ($failedItems as $item) {
            if ((int) $item['retry_count'] >= self::MAX_RETRY) {
                throw new BusinessException(409, 40902, '已达到重试上限');
            }
        }
        $now = date('Y-m-d H:i:s');
        foreach ($failedItems as $item) {
            Db::table('job_item')->where('item_id', (int) $item['item_id'])->update([
                'status'        => 'pending',
                'retry_count'   => (int) $item['retry_count'] + 1,
                'error_code'    => null,
                'error_message' => '',
                'updated_at'    => $now,
            ]);
        }
        Db::table('job')->where('job_id', $jobId)->update([
            'status'     => 'pending',
            'updated_at' => $now,
        ]);
        $this->rescanExecuteJob($jobId, $context);
        $updated = $this->findRescanJobOrFail($jobId);

        return $this->formatRescanJob($updated);
    }

    private function executeRescanItem(array $job, array $item, int $operatorId): void
    {
        $itemId = (int) $item['item_id'];
        $now = date('Y-m-d H:i:s');
        Db::table('job_item')->where('item_id', $itemId)->update([
            'status'     => 'running',
            'updated_at' => $now,
        ]);
        $targetType = (string) $item['target_type'];
        $targetKey = (string) $item['target_key'];
        if (preg_match('/(\d+)$/', $targetKey, $m) === 1) {
            $targetId = (int) $m[1];
        } else {
            $targetId = (int) $item['resource_id'];
        }
        try {
            if (!in_array($targetType, self::TARGET_TYPE_ENUM, true) || $targetId <= 0) {
                throw new BusinessException(422, 40001, '重扫目标无效');
            }
            $result = $this->scanTarget($targetType, $targetId, [
                'trigger_type' => 'rescan_rule',
                'channel'      => 'mp',
                'operator_id'  => $operatorId,
                'request_id'   => 'rescan:' . (int) $job['job_id'],
            ]);
            Db::table('job_item')->where('item_id', $itemId)->update([
                'status'        => 'success',
                'error_code'    => null,
                'error_message' => '',
                'after_value'   => $this->encodeJson([
                    'scan_id'      => (int) $result['scan']['scan_id'],
                    'result'       => (string) $result['scan']['result'],
                    'rule_version' => (int) $result['rule_version'],
                ]),
                'updated_at'    => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            $code = $e instanceof BusinessException ? $e->getBizCode() : 50000;
            $message = mb_substr($e instanceof BusinessException ? $e->getMessage() : '重扫执行失败', 0, 255);
            Db::table('job_item')->where('item_id', $itemId)->update([
                'status'        => 'failed',
                'error_code'    => $code,
                'error_message' => $message,
                'updated_at'    => date('Y-m-d H:i:s'),
            ]);
        }
    }

    private function recalcRescanJob(int $jobId): array
    {
        $rows = Db::table('job_item')->where('job_id', $jobId)->field('status')->select()->toArray();
        $success = 0;
        $failed = 0;
        foreach ($rows as $row) {
            if ((string) $row['status'] === 'success') {
                $success++;
            } elseif ((string) $row['status'] === 'failed') {
                $failed++;
            }
        }
        $total = count($rows);
        if ($failed === 0) {
            $status = 'success';
        } elseif ($success > 0) {
            $status = 'partial_failed';
        } else {
            $status = 'failed';
        }
        Db::table('job')->where('job_id', $jobId)->update([
            'status'        => $status,
            'total_count'   => $total,
            'success_count' => $success,
            'failed_count'  => $failed,
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);

        return $this->findRescanJobOrFail($jobId);
    }

    public function formatRescanJob(array $job): array
    {
        return [
            'job_id'        => (int) $job['job_id'],
            'job_type'      => (string) $job['job_type'],
            'status'        => (string) $job['status'],
            'total_count'   => (int) $job['total_count'],
            'success_count' => (int) $job['success_count'],
            'failed_count'  => (int) $job['failed_count'],
            'created_by'    => (int) $job['created_by'],
            'created_at'    => TimeFormat::rfc3339((string) $job['created_at']),
            'updated_at'    => TimeFormat::rfc3339((string) $job['updated_at']),
        ];
    }

    private function findRescanJobOrFail(int $jobId): array
    {
        $row = Db::table('job')->where('job_id', $jobId)->where('job_type', self::JOB_TYPE)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '重扫任务不存在');
        }

        return $row;
    }

    // ============================================================
    // 7. 格式化与校验辅助
    // ============================================================

    private function formatRule(array $row): array
    {
        $params = $this->decodeJson($row['params'] ?? null);
        $pattern = $row['pattern'] ?? null;
        $createdBy = (int) ($row['created_by'] ?? 0);
        $updatedBy = (int) ($row['updated_by'] ?? 0);

        return [
            'rule_id'     => (int) $row['rule_id'],
            'code'        => (string) $row['code'],
            'name'        => (string) $row['name'],
            'rule_type'   => (string) $row['rule_type'],
            'severity'    => (string) $row['severity'],
            'applies_to'  => (string) $row['applies_to'],
            'match_field' => (string) $row['match_field'],
            'pattern'     => $pattern === null ? null : (string) $pattern,
            'params'      => $params === null ? null : $params,
            'channel'     => (string) $row['channel'],
            'engine'      => (string) $row['engine'],
            'status'      => InputValidator::statusLabel((int) $row['status']),
            'version'     => (int) $row['version'],
            'description' => (string) ($row['description'] ?? ''),
            'created_by'  => $createdBy > 0 ? $createdBy : null,
            'updated_by'  => $updatedBy > 0 ? $updatedBy : null,
            'created_at'  => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'  => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function formatScan(array $row): array
    {
        return [
            'scan_id'        => (int) $row['scan_id'],
            'target_type'    => (string) $row['target_type'],
            'target_id'      => (int) $row['target_id'],
            'channel'        => (string) $row['channel'],
            'trigger_type'   => (string) $row['trigger_type'],
            'engine'         => (string) $row['engine'],
            'rule_version'   => (int) $row['rule_version'],
            'result'         => (string) $row['result'],
            'hard_hit_count' => (int) $row['hard_hit_count'],
            'warn_hit_count' => (int) $row['warn_hit_count'],
            'operator_id'    => (int) $row['operator_id'],
            'scanned_at'     => TimeFormat::rfc3339((string) $row['scanned_at']),
        ];
    }

    private function formatHit(array $row): array
    {
        $ruleId = $row['rule_id'] ?? null;

        return [
            'hit_id'          => (int) $row['hit_id'],
            'scan_id'         => (int) $row['scan_id'],
            'target_type'     => (string) $row['target_type'],
            'target_id'       => (int) $row['target_id'],
            'rule_id'         => $ruleId === null ? null : (int) $ruleId,
            'rule_code'       => (string) ($row['rule_code'] ?? ''),
            'rule_type'       => (string) $row['rule_type'],
            'severity'        => (string) $row['severity'],
            'field_name'      => (string) $row['field_name'],
            'matched_snippet' => (string) ($row['matched_snippet'] ?? ''),
            'created_at'      => TimeFormat::rfc3339((string) $row['created_at']),
        ];
    }

    private function auditScanPayload(array $detail): array
    {
        return [
            'scan_id'        => (int) $detail['scan_id'],
            'target_type'    => (string) $detail['target_type'],
            'target_id'      => (int) $detail['target_id'],
            'channel'        => (string) $detail['channel'],
            'trigger_type'   => (string) $detail['trigger_type'],
            'rule_version'   => (int) $detail['rule_version'],
            'result'         => (string) $detail['result'],
            'hard_hit_count' => (int) $detail['hard_hit_count'],
            'warn_hit_count' => (int) $detail['warn_hit_count'],
            'hit_count'      => count($detail['hits'] ?? []),
        ];
    }

    private function findRuleOrFail(int $ruleId): array
    {
        $row = Db::table('compliance_rule')->where('rule_id', $ruleId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '合规规则不存在');
        }

        return $row;
    }

    private function nullablePattern(array $data): ?string
    {
        if (!array_key_exists('pattern', $data) || $data['pattern'] === null) {
            return null;
        }
        if (!is_string($data['pattern'])) {
            InputValidator::failField('pattern', 'pattern 必须为字符串或 null');
        }
        $pattern = $data['pattern'];

        return $pattern === '' ? null : $pattern;
    }

    private function assertRegexValid(string $pattern): void
    {
        $delimiter = '~';
        $regex = $delimiter . str_replace($delimiter, '\\' . $delimiter, $pattern) . $delimiter . 'u';
        if (@preg_match($regex, '') === false) {
            InputValidator::failField('pattern', '正则表达式无效');
        }
    }

    private function decodeJson(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function encodeJson(mixed $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? 'null' : $encoded;
    }

    private function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, '1062')
            || str_contains($message, 'UNIQUE constraint');
    }

    private function assertPermission(array $context, string $permCode): void
    {
        if (!(new RbacService())->hasPermission($context, $permCode)) {
            throw new BusinessException(403, 40301, '无权限');
        }
    }

    private function adminIdOf(array $context): int
    {
        return (int) ($context['admin']['admin_id'] ?? 0);
    }
}

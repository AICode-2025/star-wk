<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 版权投诉工单（takedown_request）：C 端公开提交、后台代录/列表/详情、
 * 临时下架（pending→temp_takedown）、确认下架（temp_takedown→confirmed，撤销 active 权益保留记录）、
 * 驳回（pending→rejected）、申诉恢复（temp_takedown→restored，恢复原通道快照）。
 * 契约：contracts/admin.yaml /takedown-requests*、openapi.yaml POST /copyright/complaints。
 * 联系方式仅服务端存储与掩码输出，不写日志/审计明文；未结单以 dedupe_key 唯一键（uk_takedown_request_active_dedupe）防重复。
 */
class TakedownService
{
    public const STATUS_ENUM = ['pending', 'temp_takedown', 'confirmed', 'rejected', 'restored'];
    public const CLAIM_TYPES = ['copyright', 'trademark', 'portrait', 'other'];
    public const SORT_FIELDS = ['request_id', 'created_at', 'updated_at', 'sla_deadline_at'];
    private const UNRESOLVED_STATUSES = ['pending', 'temp_takedown'];

    /**
     * C 端公开提交版权投诉（匿名可提交；登录用户记录 user_id）。
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createFromPublic(array $data, int $userId = 0, string $ip = ''): array
    {
        $payload = $this->validateComplaintInput($data);
        $resource = Db::table('resource')->where('resource_id', $payload['resource_id'])->find();
        if ($resource === null) {
            throw new BusinessException(404, 40401, '被投诉资源不存在或未发布');
        }

        $contactHash = $payload['complainant_contact_hash'];
        $dedupeKey = $this->dedupeKey($payload['resource_id'], $contactHash);
        $existing = $this->findUnresolvedDuplicate($payload['resource_id'], $contactHash);
        if ($existing !== null) {
            if ((string) $existing['status'] === 'pending') {
                // 重复投诉合并：同资源同联系方式未结单返回既有工单（幂等）
                return $this->formatPublic($existing);
            }
            throw new BusinessException(429, 42901, '该资源已有处理中的投诉，请勿重复提交');
        }
        if ((string) $resource['status'] !== 'published') {
            throw new BusinessException(404, 40401, '被投诉资源不存在或未发布');
        }

        $now = date('Y-m-d H:i:s');
        $slaDeadline = $this->slaDeadline($now);
        $requestId = 0;
        try {
            $requestId = (int) Db::table('takedown_request')->insertGetId([
                'complaint_no'              => $this->generateComplaintNo(),
                'resource_id'               => $payload['resource_id'],
                'resource_title'            => mb_substr((string) $resource['title'], 0, 255),
                'complainant_name'          => $payload['complainant_name'],
                'complainant_contact'       => $payload['complainant_contact'],
                'complainant_contact_hash'  => $contactHash,
                'claim_type'                => $payload['claim_type'],
                'reason'                    => $payload['reason'],
                'evidence_urls'             => json_encode($payload['evidence_urls'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status'                    => 'pending',
                'sla_deadline_at'           => $slaDeadline,
                'temp_takedown_at'          => null,
                'confirmed_at'              => null,
                'rejected_at'               => null,
                'restored_at'               => null,
                'handled_by'                => 0,
                'resolution_note'           => '',
                'channel_snapshot'          => null,
                'dedupe_key'                => $dedupeKey,
                'user_id'                   => max(0, $userId),
                'source'                    => 'c_end',
                'version'                   => 1,
                'created_at'                => $now,
                'updated_at'                => $now,
            ]);
        } catch (\Throwable $e) {
            if ($this->isDuplicateKey($e)) {
                $existing = $this->findUnresolvedDuplicate($payload['resource_id'], $contactHash);
                if ($existing !== null && (string) $existing['status'] === 'pending') {
                    return $this->formatPublic($existing);
                }
                throw new BusinessException(429, 42901, '该资源已有处理中的投诉，请勿重复提交');
            }
            throw $e;
        }

        $row = $this->findOrFail($requestId);
        (new AuditService())->write(
            0,
            'takedown_request.create',
            'takedown_request',
            (string) $requestId,
            null,
            $this->auditTicketPayload($row) + ['source' => 'c_end', 'ip' => $ip],
            $ip !== '' ? $ip : null
        );

        return $this->formatPublic($row);
    }

    /**
     * 管理端后台代录/创建版权投诉工单。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function createByAdmin(array $data, array $context): array
    {
        $this->assertPermission($context, 'resource.takedown');
        $payload = $this->validateComplaintInput($data);
        $resource = Db::table('resource')->where('resource_id', $payload['resource_id'])->find();
        if ($resource === null) {
            InputValidator::failField('resource_id', '被投诉资源不存在', 40002);
        }

        $contactHash = $payload['complainant_contact_hash'];
        $dedupeKey = $this->dedupeKey($payload['resource_id'], $contactHash);
        if ($this->findUnresolvedDuplicate($payload['resource_id'], $contactHash) !== null) {
            throw new BusinessException(409, 40901, '该投诉人对该资源已有未结单投诉');
        }

        $now = date('Y-m-d H:i:s');
        $slaDeadline = $this->slaDeadline($now);
        $adminId = $this->adminIdOf($context);
        $requestId = 0;
        try {
            $requestId = (int) Db::table('takedown_request')->insertGetId([
                'complaint_no'              => $this->generateComplaintNo(),
                'resource_id'               => $payload['resource_id'],
                'resource_title'            => mb_substr((string) $resource['title'], 0, 255),
                'complainant_name'          => $payload['complainant_name'],
                'complainant_contact'       => $payload['complainant_contact'],
                'complainant_contact_hash'  => $contactHash,
                'claim_type'                => $payload['claim_type'],
                'reason'                    => $payload['reason'],
                'evidence_urls'             => json_encode($payload['evidence_urls'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status'                    => 'pending',
                'sla_deadline_at'           => $slaDeadline,
                'temp_takedown_at'          => null,
                'confirmed_at'              => null,
                'rejected_at'               => null,
                'restored_at'               => null,
                'handled_by'                => 0,
                'resolution_note'           => '',
                'channel_snapshot'          => null,
                'dedupe_key'                => $dedupeKey,
                'user_id'                   => 0,
                'source'                    => 'admin',
                'version'                   => 1,
                'created_at'                => $now,
                'updated_at'                => $now,
            ]);
        } catch (\Throwable $e) {
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '该投诉人对该资源已有未结单投诉');
            }
            throw $e;
        }

        $row = $this->findOrFail($requestId);
        (new AuditService())->write(
            $adminId,
            'takedown_request.create',
            'takedown_request',
            (string) $requestId,
            null,
            $this->auditTicketPayload($row) + ['source' => 'admin']
        );

        return $this->format($row);
    }

    /**
     * 管理端投诉工单分页列表（默认 request_id:desc）。
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function list(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField = 'request_id',
        string $sortDir = 'desc'
    ): array {
        $sortMap = [
            'request_id'      => 'request_id',
            'created_at'      => 'created_at',
            'updated_at'      => 'updated_at',
            'sla_deadline_at' => 'sla_deadline_at',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('takedown_request');
        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::STATUS_ENUM));
        }
        $resourceId = $filters['resource_id'] ?? '';
        if ($resourceId !== null && $resourceId !== '') {
            $query->where('resource_id', InputValidator::intValue('resource_id', $resourceId, 1));
        }
        $claimType = $filters['claim_type'] ?? '';
        if ($claimType !== null && $claimType !== '') {
            $query->where('claim_type', InputValidator::enumValue('claim_type', $claimType, self::CLAIM_TYPES));
        }
        foreach (['created_from' => '>=', 'created_to' => '<='] as $field => $op) {
            $raw = $filters[$field] ?? '';
            if ($raw !== null && $raw !== '') {
                $dt = InputValidator::dateTime($field, $raw);
                if ($dt !== null) {
                    $query->where('created_at', $op, $dt);
                }
            }
        }

        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)->page($page, $pageSize)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->format($row);
        }

        return ['list' => $list, 'total' => $total, 'page' => $page, 'page_size' => $pageSize];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $requestId): array
    {
        return $this->format($this->findOrFail($requestId));
    }

    /**
     * 临时下架：仅 pending 工单；资源 published→takedown_pending，清空通道可见性，不撤销已购权益。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function tempTakedown(int $requestId, array $data, array $context): array
    {
        $row = $this->findOrFail($requestId);
        $this->assertPermission($context, 'resource.takedown');
        $this->requireConfirm($data);
        $note = InputValidator::optionalString($data, 'note', 255, true, '') ?? '';
        if ((string) $row['status'] !== 'pending') {
            throw new BusinessException(409, 40902, '仅 pending 工单可执行临时下架');
        }
        $resource = $this->findResourceForContext($row, $context);
        if ((string) $resource['status'] !== 'published') {
            throw new BusinessException(409, 40902, '仅 published 状态资源可进入侵权临时下架');
        }

        $extra = $this->decodeJson($resource['extra'] ?? null);
        $hadChannels = is_array($extra) && array_key_exists('channels', $extra) && is_array($extra['channels']);
        $extraChannels = $hadChannels ? array_values(array_map('strval', $extra['channels'])) : [];
        $channelRows = [];
        foreach (Db::table('resource_channel')->where('resource_id', (int) $resource['resource_id'])
            ->order('channel_id', 'asc')->select()->toArray() as $chRow) {
            $channelRows[] = [
                'channel'    => (string) $chRow['channel'],
                'platform'   => (string) $chRow['platform'],
                'is_visible' => (int) $chRow['is_visible'],
            ];
        }
        $snapshot = [
            'extra_is_null'  => $resource['extra'] === null,
            'has_channels'   => $hadChannels,
            'channels'       => $extraChannels,
            'resource_channel' => $channelRows,
        ];

        $extraAfter = is_array($extra) ? $extra : [];
        $extraAfter['channels'] = [];
        $adminId = $this->adminIdOf($context);
        $now = date('Y-m-d H:i:s');
        $beforeResource = $this->auditResourcePayload($resource);

        Db::startTrans();
        try {
            $ticketUpdate = [
                'status'           => 'temp_takedown',
                'temp_takedown_at' => $now,
                'handled_by'       => $adminId,
                'channel_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'version'          => (int) $row['version'] + 1,
                'updated_at'       => $now,
            ];
            if ($note !== '') {
                $ticketUpdate['resolution_note'] = $note;
            }
            $affected = Db::table('takedown_request')
                ->where('request_id', $requestId)
                ->where('status', 'pending')
                ->where('version', (int) $row['version'])
                ->update($ticketUpdate);
            if ((int) $affected === 0) {
                throw new BusinessException(409, 40902, '工单状态已变更，请刷新后重试');
            }
            $resAffected = Db::table('resource')
                ->where('resource_id', (int) $resource['resource_id'])
                ->where('status', 'published')
                ->update([
                    'status'     => 'takedown_pending',
                    'extra'      => json_encode($extraAfter, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => $now,
                ]);
            if ((int) $resAffected === 0) {
                throw new BusinessException(409, 40902, '仅 published 状态资源可进入侵权临时下架');
            }
            Db::table('resource_channel')
                ->where('resource_id', (int) $resource['resource_id'])
                ->update(['is_visible' => 0, 'updated_at' => $now]);

            $afterTicket = $this->findOrFail($requestId);
            $resourceAfter = Db::table('resource')->where('resource_id', (int) $resource['resource_id'])->find();
            $afterResource = $this->auditResourcePayload($resourceAfter === null ? $resource : $resourceAfter);
            $afterResource['takedown_stage'] = 'takedown_pending';
            $afterResource['reason'] = (string) $row['reason'];
            $afterResource['ticket_no'] = (string) $row['complaint_no'];

            $audit = new AuditService();
            $audit->write(
                $adminId,
                'takedown_request.temp_takedown',
                'takedown_request',
                (string) $requestId,
                ['status' => (string) $row['status']],
                $this->auditTicketPayload($afterTicket) + ['note' => $note]
            );
            $audit->write(
                $adminId,
                'resource.takedown_pending',
                'resource',
                (string) $resource['resource_id'],
                $beforeResource,
                $afterResource
            );
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        return $this->detail($requestId);
    }

    /**
     * 确认下架：仅 temp_takedown 工单；资源 takedown_pending→takedown，
     * 同事务撤销该资源全部 active 权益为 revoked（保留记录、version+1）。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function confirmTakedown(int $requestId, array $data, array $context): array
    {
        $row = $this->findOrFail($requestId);
        $this->assertPermission($context, 'resource.takedown');
        $this->requireConfirm($data);
        $note = InputValidator::optionalString($data, 'note', 255, true, '') ?? '';
        if ((string) $row['status'] !== 'temp_takedown') {
            throw new BusinessException(409, 40902, '仅 temp_takedown 工单可确认下架');
        }
        $resource = $this->findResourceForContext($row, $context);
        if ((string) $resource['status'] !== 'takedown_pending') {
            throw new BusinessException(409, 40902, '仅 takedown_pending 状态资源可确认下架');
        }

        $adminId = $this->adminIdOf($context);
        $now = date('Y-m-d H:i:s');
        $beforeResource = $this->auditResourcePayload($resource);
        $revokedIds = [];
        $entitlementAudits = [];

        Db::startTrans();
        try {
            $ticketUpdate = [
                'status'       => 'confirmed',
                'confirmed_at' => $now,
                'handled_by'   => $adminId,
                'dedupe_key'   => null,
                'version'      => (int) $row['version'] + 1,
                'updated_at'   => $now,
            ];
            if ($note !== '') {
                $ticketUpdate['resolution_note'] = $note;
            }
            $affected = Db::table('takedown_request')
                ->where('request_id', $requestId)
                ->where('status', 'temp_takedown')
                ->where('version', (int) $row['version'])
                ->update($ticketUpdate);
            if ((int) $affected === 0) {
                throw new BusinessException(409, 40902, '工单状态已变更，请刷新后重试');
            }

            $extra = $this->decodeJson($resource['extra'] ?? null);
            $extraAfter = is_array($extra) ? $extra : [];
            $extraAfter['channels'] = [];
            $resAffected = Db::table('resource')
                ->where('resource_id', (int) $resource['resource_id'])
                ->where('status', 'takedown_pending')
                ->update([
                    'status'     => 'takedown',
                    'extra'      => json_encode($extraAfter, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => $now,
                ]);
            if ((int) $resAffected === 0) {
                throw new BusinessException(409, 40902, '仅 takedown_pending 状态资源可确认下架');
            }
            Db::table('resource_channel')
                ->where('resource_id', (int) $resource['resource_id'])
                ->update(['is_visible' => 0, 'updated_at' => $now]);

            $activeRows = Db::table('entitlement')
                ->where('resource_id', (int) $resource['resource_id'])
                ->where('status', 'active')
                ->order('entitlement_id', 'asc')
                ->select()
                ->toArray();
            foreach ($activeRows as $entRow) {
                $entId = (int) $entRow['entitlement_id'];
                $newVersion = (int) $entRow['version'] + 1;
                $entAffected = Db::table('entitlement')
                    ->where('entitlement_id', $entId)
                    ->where('status', 'active')
                    ->update([
                        'status'     => 'revoked',
                        'version'    => $newVersion,
                        'updated_at' => $now,
                    ]);
                if ((int) $entAffected === 0) {
                    continue;
                }
                $revokedIds[] = $entId;
                $beforeEnt = [
                    'entitlement_id' => $entId,
                    'user_id'        => (int) $entRow['user_id'],
                    'resource_id'    => (int) $entRow['resource_id'],
                    'status'         => 'active',
                    'version'        => (int) $entRow['version'],
                ];
                $afterEnt = $beforeEnt;
                $afterEnt['status'] = 'revoked';
                $afterEnt['version'] = $newVersion;
                $afterEnt['reason'] = (string) $row['reason'];
                $afterEnt['via'] = 'resource.takedown';
                $entitlementAudits[] = [$entId, $beforeEnt, $afterEnt];
            }

            $afterTicket = $this->findOrFail($requestId);
            $resourceAfter = Db::table('resource')->where('resource_id', (int) $resource['resource_id'])->find();
            $afterResource = $this->auditResourcePayload($resourceAfter === null ? $resource : $resourceAfter);
            $afterResource['takedown_stage'] = 'takedown';
            $afterResource['reason'] = (string) $row['reason'];
            $afterResource['ticket_no'] = (string) $row['complaint_no'];
            $afterResource['revoked_entitlement_count'] = count($revokedIds);
            $afterResource['revoked_entitlement_ids'] = $revokedIds;

            $audit = new AuditService();
            $audit->write(
                $adminId,
                'takedown_request.confirm_takedown',
                'takedown_request',
                (string) $requestId,
                ['status' => (string) $row['status']],
                $this->auditTicketPayload($afterTicket) + ['note' => $note, 'revoked_entitlement_count' => count($revokedIds)]
            );
            $audit->write(
                $adminId,
                'resource.takedown',
                'resource',
                (string) $resource['resource_id'],
                $beforeResource,
                $afterResource
            );
            foreach ($entitlementAudits as [$entId, $beforeEnt, $afterEnt]) {
                $audit->write($adminId, 'entitlement.revoke', 'entitlement', (string) $entId, $beforeEnt, $afterEnt);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        return $this->detail($requestId);
    }

    /**
     * 驳回：仅 pending 工单（temp_takedown 需先恢复），reason 必填。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function reject(int $requestId, array $data, array $context): array
    {
        $row = $this->findOrFail($requestId);
        $this->assertPermission($context, 'resource.takedown');
        $this->requireConfirm($data);
        $reason = InputValidator::requireString($data, 'reason', 255);
        $this->assertNoControlChars($reason, 'reason');
        if ((string) $row['status'] !== 'pending') {
            throw new BusinessException(409, 40902, '仅 pending 工单可驳回（temp_takedown 需先恢复）');
        }
        $this->findResourceForContext($row, $context);

        $adminId = $this->adminIdOf($context);
        $now = date('Y-m-d H:i:s');
        Db::startTrans();
        try {
            $affected = Db::table('takedown_request')
                ->where('request_id', $requestId)
                ->where('status', 'pending')
                ->where('version', (int) $row['version'])
                ->update([
                    'status'          => 'rejected',
                    'rejected_at'     => $now,
                    'handled_by'      => $adminId,
                    'resolution_note' => $reason,
                    'dedupe_key'      => null,
                    'version'         => (int) $row['version'] + 1,
                    'updated_at'      => $now,
                ]);
            if ((int) $affected === 0) {
                throw new BusinessException(409, 40902, '工单状态已变更，请刷新后重试');
            }
            $afterTicket = $this->findOrFail($requestId);
            (new AuditService())->write(
                $adminId,
                'takedown_request.reject',
                'takedown_request',
                (string) $requestId,
                ['status' => (string) $row['status']],
                $this->auditTicketPayload($afterTicket) + ['reason' => $reason]
            );
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        return $this->detail($requestId);
    }

    /**
     * 申诉恢复：仅 temp_takedown 工单，reason 必填；资源 takedown_pending→published 并恢复原通道快照。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function restore(int $requestId, array $data, array $context): array
    {
        $row = $this->findOrFail($requestId);
        $this->assertPermission($context, 'resource.takedown');
        $this->requireConfirm($data);
        $reason = InputValidator::requireString($data, 'reason', 255);
        $this->assertNoControlChars($reason, 'reason');
        if ((string) $row['status'] !== 'temp_takedown') {
            throw new BusinessException(409, 40902, '仅 temp_takedown 工单可恢复');
        }
        $resource = $this->findResourceForContext($row, $context);
        if ((string) $resource['status'] !== 'takedown_pending') {
            throw new BusinessException(409, 40902, '仅 takedown_pending 状态资源可恢复');
        }

        $adminId = $this->adminIdOf($context);
        $now = date('Y-m-d H:i:s');
        $beforeResource = $this->auditResourcePayload($resource);
        $snapshot = $this->decodeJson($row['channel_snapshot'] ?? null);
        $currentExtra = $this->decodeJson($resource['extra'] ?? null);

        if (is_array($snapshot) && array_key_exists('extra_is_null', $snapshot)) {
            if ((bool) $snapshot['extra_is_null']) {
                $restoredExtra = null;
            } else {
                $restoredExtra = is_array($currentExtra) ? $currentExtra : [];
                if (!empty($snapshot['has_channels']) && is_array($snapshot['channels'] ?? null)) {
                    $restoredExtra['channels'] = array_values(array_map('strval', $snapshot['channels']));
                } else {
                    unset($restoredExtra['channels']);
                }
            }
        } else {
            $restoredExtra = is_array($currentExtra) ? $currentExtra : [];
        }

        Db::startTrans();
        try {
            $affected = Db::table('takedown_request')
                ->where('request_id', $requestId)
                ->where('status', 'temp_takedown')
                ->where('version', (int) $row['version'])
                ->update([
                    'status'          => 'restored',
                    'restored_at'     => $now,
                    'handled_by'      => $adminId,
                    'resolution_note' => $reason,
                    'dedupe_key'      => null,
                    'version'         => (int) $row['version'] + 1,
                    'updated_at'      => $now,
                ]);
            if ((int) $affected === 0) {
                throw new BusinessException(409, 40902, '工单状态已变更，请刷新后重试');
            }
            $resourceUpdate = [
                'status'     => 'published',
                'extra'      => $restoredExtra === null ? null : json_encode($restoredExtra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => $now,
            ];
            $resAffected = Db::table('resource')
                ->where('resource_id', (int) $resource['resource_id'])
                ->where('status', 'takedown_pending')
                ->update($resourceUpdate);
            if ((int) $resAffected === 0) {
                throw new BusinessException(409, 40902, '仅 takedown_pending 状态资源可恢复');
            }
            if (is_array($snapshot) && is_array($snapshot['resource_channel'] ?? null)) {
                foreach ($snapshot['resource_channel'] as $chRow) {
                    if (!is_array($chRow)) {
                        continue;
                    }
                    Db::table('resource_channel')
                        ->where('resource_id', (int) $resource['resource_id'])
                        ->where('channel', (string) ($chRow['channel'] ?? ''))
                        ->where('platform', (string) ($chRow['platform'] ?? ''))
                        ->update([
                            'is_visible' => (int) ($chRow['is_visible'] ?? 0) ? 1 : 0,
                            'updated_at' => $now,
                        ]);
                }
            }

            $afterTicket = $this->findOrFail($requestId);
            $resourceAfter = Db::table('resource')->where('resource_id', (int) $resource['resource_id'])->find();
            $afterResource = $this->auditResourcePayload($resourceAfter === null ? $resource : $resourceAfter);
            $afterResource['takedown_stage'] = 'restored';
            $afterResource['reason'] = $reason;
            $afterResource['ticket_no'] = (string) $row['complaint_no'];

            $audit = new AuditService();
            $audit->write(
                $adminId,
                'takedown_request.restore',
                'takedown_request',
                (string) $requestId,
                ['status' => (string) $row['status']],
                $this->auditTicketPayload($afterTicket) + ['reason' => $reason]
            );
            $audit->write(
                $adminId,
                'resource.restore',
                'resource',
                (string) $resource['resource_id'],
                $beforeResource,
                $afterResource
            );
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        return $this->detail($requestId);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function validateComplaintInput(array $data): array
    {
        if (!array_key_exists('resource_id', $data) || $data['resource_id'] === null || $data['resource_id'] === '') {
            InputValidator::failField('resource_id', 'resource_id 必填');
        }
        $resourceId = InputValidator::intValue('resource_id', $data['resource_id'], 1);

        $name = InputValidator::requireString($data, 'complainant_name', 100);
        $this->assertNoControlChars($name, 'complainant_name');
        $contact = InputValidator::requireString($data, 'complainant_contact', 128);
        $this->assertNoControlChars($contact, 'complainant_contact');
        if (mb_strlen($contact) < 3) {
            InputValidator::failField('complainant_contact', 'complainant_contact 长度不能少于 3');
        }
        $claimType = InputValidator::requireEnum($data, 'claim_type', self::CLAIM_TYPES);
        $reason = InputValidator::requireString($data, 'reason', 2000);
        $this->assertNoControlChars($reason, 'reason');

        $cleanUrls = [];
        if (array_key_exists('evidence_urls', $data) && $data['evidence_urls'] !== null) {
            if (!is_array($data['evidence_urls'])) {
                InputValidator::failField('evidence_urls', 'evidence_urls 必须为数组');
            }
            $urls = $data['evidence_urls'];
            if (count($urls) > 10) {
                InputValidator::failField('evidence_urls', 'evidence_urls 最多 10 条');
            }
            foreach ($urls as $item) {
                if (!is_string($item)) {
                    InputValidator::failField('evidence_urls', 'evidence_urls 元素必须为字符串');
                }
                $url = trim($item);
                if ($url === '') {
                    InputValidator::failField('evidence_urls', 'evidence_urls 不能包含空链接');
                }
                if (mb_strlen($url) > 512) {
                    InputValidator::failField('evidence_urls', 'evidence_urls 单条长度不能超过 512');
                }
                $this->assertNoControlChars($url, 'evidence_urls');
                $parts = parse_url($url);
                $scheme = is_array($parts) && isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
                $host = is_array($parts) && isset($parts['host']) ? (string) $parts['host'] : '';
                if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
                    InputValidator::failField('evidence_urls', 'evidence_urls 仅支持 http/https 链接');
                }
                $cleanUrls[] = $url;
            }
        }

        return [
            'resource_id'              => $resourceId,
            'complainant_name'         => $name,
            'complainant_contact'      => $contact,
            'complainant_contact_hash' => $this->contactHash($contact),
            'claim_type'               => $claimType,
            'reason'                   => $reason,
            'evidence_urls'            => array_values($cleanUrls),
        ];
    }

    private function assertNoControlChars(string $value, string $field): void
    {
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            InputValidator::failField($field, "{$field} 含非法控制字符");
        }
    }

    private function contactHash(string $contact): string
    {
        return hash('sha256', mb_strtolower(trim($contact)));
    }

    private function dedupeKey(int $resourceId, string $contactHash): string
    {
        return hash('sha256', $resourceId . '|' . $contactHash);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findUnresolvedDuplicate(int $resourceId, string $contactHash): ?array
    {
        $row = Db::table('takedown_request')
            ->where('resource_id', $resourceId)
            ->where('complainant_contact_hash', $contactHash)
            ->whereIn('status', self::UNRESOLVED_STATUSES)
            ->order('request_id', 'desc')
            ->find();

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $requestId): array
    {
        $row = Db::table('takedown_request')->where('request_id', $requestId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '投诉工单不存在');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function findResourceForContext(array $row, array $context): array
    {
        $resource = Db::table('resource')->where('resource_id', (int) $row['resource_id'])->find();
        if ($resource === null) {
            throw new BusinessException(404, 40401, '被投诉资源不存在');
        }
        (new ResourceService())->assertAccess($resource, $context);

        return $resource;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function requireConfirm(array $data): void
    {
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        $evidence = $this->decodeJson($row['evidence_urls'] ?? null);
        $evidenceUrls = [];
        if (is_array($evidence)) {
            foreach ($evidence as $url) {
                if (is_string($url)) {
                    $evidenceUrls[] = $url;
                }
            }
        }
        $handledBy = (int) ($row['handled_by'] ?? 0);
        $note = (string) ($row['resolution_note'] ?? '');

        return [
            'request_id'                  => (int) $row['request_id'],
            'complaint_no'                => (string) $row['complaint_no'],
            'resource_id'                 => (int) $row['resource_id'],
            'resource_title'              => (string) ($row['resource_title'] ?? '') !== '' ? (string) $row['resource_title'] : null,
            'complainant_name'            => (string) $row['complainant_name'],
            'complainant_contact_masked'  => $this->maskContact((string) ($row['complainant_contact'] ?? '')),
            'claim_type'                  => (string) $row['claim_type'],
            'reason'                      => (string) $row['reason'],
            'evidence_urls'               => $evidenceUrls,
            'status'                      => (string) $row['status'],
            'sla_deadline_at'             => TimeFormat::rfc3339((string) $row['sla_deadline_at']),
            'temp_takedown_at'            => $this->formatTime($row['temp_takedown_at'] ?? null),
            'confirmed_at'                => $this->formatTime($row['confirmed_at'] ?? null),
            'rejected_at'                 => $this->formatTime($row['rejected_at'] ?? null),
            'restored_at'                 => $this->formatTime($row['restored_at'] ?? null),
            'handled_by'                  => $handledBy > 0 ? $handledBy : null,
            'resolution_note'             => $note !== '' ? $note : null,
            'created_at'                  => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'                  => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatPublic(array $row): array
    {
        return [
            'complaint_no'    => (string) $row['complaint_no'],
            'status'          => 'pending',
            'sla_deadline_at' => TimeFormat::rfc3339((string) $row['sla_deadline_at']),
            'submitted_at'    => TimeFormat::rfc3339((string) $row['created_at']),
        ];
    }

    private function formatTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return TimeFormat::rfc3339((string) $value);
    }

    private function maskContact(string $contact): string
    {
        $value = trim($contact);
        $len = mb_strlen($value);
        if ($len === 0) {
            return '';
        }
        $at = mb_strpos($value, '@');
        if ($at !== false) {
            $local = mb_substr($value, 0, $at);
            $domain = mb_substr($value, $at);
            $localLen = mb_strlen($local);
            if ($localLen <= 1) {
                return '*' . $domain;
            }

            return mb_substr($local, 0, 1) . str_repeat('*', max(1, $localLen - 1)) . $domain;
        }
        if ($len <= 2) {
            return str_repeat('*', $len);
        }
        if ($len <= 7) {
            return mb_substr($value, 0, 1) . str_repeat('*', $len - 2) . mb_substr($value, -1);
        }

        return mb_substr($value, 0, 3) . str_repeat('*', $len - 7) . mb_substr($value, -4);
    }

    private function generateComplaintNo(): string
    {
        $prefix = trim((string) config('takedown.complaint_no_prefix', 'CP'));
        if ($prefix === '') {
            $prefix = 'CP';
        }

        return $prefix . date('Ymd') . strtoupper(bin2hex(random_bytes(6)));
    }

    private function slaDeadline(string $createdAt): string
    {
        $hours = max(1, (int) config('takedown.sla_hours', 48));
        $ts = strtotime($createdAt);
        if ($ts === false) {
            $ts = time();
        }

        return date('Y-m-d H:i:s', $ts + $hours * 3600);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function auditTicketPayload(array $row): array
    {
        return [
            'request_id'                 => (int) $row['request_id'],
            'complaint_no'               => (string) $row['complaint_no'],
            'resource_id'                => (int) $row['resource_id'],
            'claim_type'                 => (string) $row['claim_type'],
            'status'                     => (string) $row['status'],
            'sla_deadline_at'            => (string) $row['sla_deadline_at'],
            'complainant_contact_masked' => $this->maskContact((string) ($row['complainant_contact'] ?? '')),
            'evidence_count'             => count($this->decodeJson($row['evidence_urls'] ?? null) ?? []),
            'handled_by'                 => (int) ($row['handled_by'] ?? 0) > 0 ? (int) $row['handled_by'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function auditResourcePayload(array $row): array
    {
        $extra = $this->decodeJson($row['extra'] ?? null);
        $channels = is_array($extra) && isset($extra['channels']) && is_array($extra['channels'])
            ? array_values(array_map('strval', $extra['channels']))
            : [];

        return [
            'resource_id'  => (int) $row['resource_id'],
            'title'        => (string) ($row['title'] ?? ''),
            'status'       => (string) ($row['status'] ?? ''),
            'storage_kind' => (string) ($row['storage_kind'] ?? ''),
            'channels'     => $channels,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJson(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw)) {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry') || str_contains($message, '1062');
    }

    private function assertPermission(array $context, string $permission): void
    {
        $permissions = $context['permissions'] ?? ($context['admin']['permissions'] ?? []);
        if (!is_array($permissions) || !in_array($permission, $permissions, true)) {
            throw new BusinessException(403, 40301, "缺少 {$permission} 权限");
        }
    }

    private function adminIdOf(array $context): int
    {
        return (int) ($context['admin']['admin_id'] ?? 0);
    }
}

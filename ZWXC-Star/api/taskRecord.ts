/** 激励任务域（TaskRecord 控制器）：route.php:77-78 需登录 */
import { post } from '../common/request'

/** 记录一次激励视频任务（TaskRecord.php createTaskRecord） */
export function createTaskRecord(sucaiId: number): Promise<{ task_record_id?: number }> {
	return post<{ task_record_id?: number }>('TaskRecord/createTaskRecord', { data: { sucai_id: sucaiId }, needAuth: true })
}

/** 任务记录（TaskRecord.php getTaskRecord）：无记录时返回 task_record_id:0 全零行 */
export interface TaskRecordResult {
	task_record_id?: number
	sucai_id?: number
	status?: number
	is_finish?: number
	is_finish_video?: number
	record?: TaskRecordResult | null
}

export function getTaskRecord(sucaiId: number): Promise<{ data?: TaskRecordResult } & TaskRecordResult> {
	return post<{ data?: TaskRecordResult } & TaskRecordResult>('TaskRecord/getTaskRecord', {
		data: { sucai_id: sucaiId },
		needAuth: true
	})
}

export function finishVideoTask(params: { task_record_id: number; sucai_id: number }): Promise<unknown> {
	return post<unknown>('TaskRecord/finishVideoTask', { data: params as unknown as Record<string, unknown>, needAuth: true })
}

/** 今日已完成视频任务次数（TaskRecord.php getDayVideoFinishCount）：后端返回标量数字 */
export function getDayVideoFinishCount(): Promise<number> {
	return post<number>('TaskRecord/getDayVideoFinishCount', { needAuth: true })
}

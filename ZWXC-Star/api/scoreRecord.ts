/** 积分记录域（ScoreRecord 控制器）：route.php:69 需登录 */
import { post } from '../common/request'
import type { ScoreRecordItem } from '../types/models'

/** 今日积分概览（ScoreRecord.php:35-62）：todayScore/userScore/todaySign/is_sign_video/sign_score */
export interface TodayScoreResult {
	todayScore?: number
	todayUnlockSucaiRecord?: number
	todaySign?: number
	userScore?: number
	today_score?: number
	is_sign?: number
	sign_score?: number
	is_sign_video?: number
	user_score?: number
}

export function getTodayScore(): Promise<TodayScoreResult> {
	return post<TodayScoreResult>('ScoreRecord/getTodayScore', { needAuth: true })
}

export function findScoreRecordList(params: { page?: number; limit?: number } = {}): Promise<{ data?: ScoreRecordItem[]; total?: number }> {
	return post<{ data?: ScoreRecordItem[]; total?: number }>('ScoreRecord/findList', {
		data: params as unknown as Record<string, unknown>,
		needAuth: true
	})
}

/** 签到（ScoreRecord.php:64）：is_sign_video 开启时须传 is_video_finish=1 */
export function signScore(params: { is_video_finish?: number } = {}): Promise<{ score?: number }> {
	return post<{ score?: number }>('ScoreRecord/sign', { data: params as unknown as Record<string, unknown>, needAuth: true })
}

/** 社群域（SocialGroup 控制器）：route.php:26 公开
 *  findList 固定只返回 status=1；字段见 SocialGroup.php:58-69（name/keyword/desc/url/qrcode/status）。 */
import { post } from '../common/request'
import type { SocialGroup } from '../types/models'

export function findSocialGroupList(): Promise<{ data?: SocialGroup[]; total?: number }> {
	return post<{ data?: SocialGroup[]; total?: number }>('SocialGroup/findList')
}

export function findSocialGroup(socialGroupId: number): Promise<{ data?: SocialGroup }> {
	return post<{ data?: SocialGroup }>('SocialGroup/find', { data: { social_group_id: socialGroupId } })
}

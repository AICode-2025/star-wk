/** 轮播域（Swiper 控制器）：route.php:30 公开 */
import { post } from '../common/request'

/** Swiper/findList（Swiper.php:13）：{ data: [...] } */
export interface SwiperItem {
	swiper_id: number
	title?: string
	image: string
	url?: string
	sort?: number
}

export function findSwiperList(): Promise<{ data?: SwiperItem[] }> {
	return post<{ data?: SwiperItem[] }>('Swiper/findList')
}

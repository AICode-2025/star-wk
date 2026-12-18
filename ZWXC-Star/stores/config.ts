/** 全局配置：应用编码、站点配置（无 tenant_id） */
import { defineStore } from 'pinia'
import { ref } from 'vue'
import { env, APP_CODE, type AppCode } from '../common/env'

export const useConfigStore = defineStore('config', () => {
	const appCode = ref<AppCode>(env.appCode)
	const siteName = ref<string>('星辰微库')

	function setAppCode(code: AppCode): void {
		appCode.value = code
	}

	return { appCode, siteName, setAppCode, APP_CODE }
})

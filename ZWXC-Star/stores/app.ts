/** 全局应用态：网络、主题、导航状态 */
import { defineStore } from 'pinia'
import { ref } from 'vue'

export const useAppStore = defineStore('app', () => {
	const networkOk = ref<boolean>(true)
	const theme = ref<'light'>('light')

	function setNetwork(ok: boolean): void {
		networkOk.value = ok
	}

	return { networkOk, theme, setNetwork }
})

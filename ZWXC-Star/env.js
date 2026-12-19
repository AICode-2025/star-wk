// uni-app (x) 自动化测试启动配置（被 @dcloudio/uni-automator 读取）
// 参考文档: https://uniapp.dcloud.net.cn/worktile/auto/hbuilderx-extension/#envjs
const chromePath = process.env.CHROME_PATH || ''
module.exports = {
	"is-custom-runtime": false,
	"UNI_TEST_CUSTOM_ENV": {},
	// compile: true 由 automator 用 HBuilderX 内置编译器现编译一份 H5 dev 产物，
	// 不复用 5173 上人工启动的 dev server（避免缓存/热更新状态干扰测试结果）
	"compile": true,
	"h5": {
		"options": {
			"headless": false,
			// 本机 Chrome 路径：通过环境变量 CHROME_PATH 传入；未设置时留空让 automator 自行定位
			// （HBuilderX 内置 playwright 会尝试系统默认安装路径）
			"executablePath": chromePath,
			"defaultViewport": {
				"width": 375,
				"height": 667
			}
		},
		"executablePath": ""
	},
	"mp-weixin": {
		"port": 9420,
		"account": "",
		"args": "",
		"cwd": "",
		"launch": true,
		"teardown": "disconnect",
		"remote": false,
		"executablePath": ""
	}
}

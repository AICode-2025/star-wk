/**
 * uni-app (x) 自动化测试配置（H5 / 小程序）
 *
 * 运行入口：npm run test:web（见 test/uni-test-runner.js）
 * - 测试环境 / teardown 直接复用 HBuilderX 内置的 @dcloudio/uni-automator，
 *   项目内只需安装 jest + jest-environment-node（不复制 automator 源码）。
 * - HBuilderX 安装目录可用环境变量 HBUILDERX_HOME 覆盖，默认 D:/HBuilderX。
 */
const fs = require('fs')
const path = require('path')

const HX_ROOT = process.env.HBUILDERX_HOME
if (!HX_ROOT) {
	throw new Error(
		'[uni-auto-test] 未设置环境变量 HBUILDERX_HOME。' +
		'请设置 HBUILDERX_HOME 指向 HBuilderX 安装目录（如 /opt/HBuilderX 或 ~/HBuilderX），' +
		'然后再运行测试脚本。'
	)
}
const AUTOMATOR_DIST = path.join(HX_ROOT, 'plugins/uniapp-cli-vite/node_modules/@dcloudio/uni-automator/dist')

if (!fs.existsSync(AUTOMATOR_DIST)) {
	throw new Error(
		'[uni-auto-test] 未找到 HBuilderX 内置 uni-automator：' + AUTOMATOR_DIST +
		'。请检查 HBUILDERX_HOME 指向的目录是否包含 plugins/uniapp-cli-vite。'
	)
}

module.exports = {
	rootDir: __dirname,
	testEnvironment: path.join(AUTOMATOR_DIST, 'environment.js'),
	globalTeardown: path.join(AUTOMATOR_DIST, 'teardown.js'),
	// 页面首屏要等接口（本地后端 127.0.0.1:8899）返回，单例超时放宽
	testTimeout: 60000,
	moduleFileExtensions: ['js', 'json'],
	testMatch: ['<rootDir>/pages/**/*.test.js', '<rootDir>/pagesSub/**/*.test.js'],
	testPathIgnorePatterns: ['/node_modules/', '/unpackage/'],
	watchPathIgnorePatterns: ['/node_modules/', '/unpackage/', '/.git/']
}

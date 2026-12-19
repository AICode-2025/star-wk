#!/usr/bin/env node
/**
 * uni-app (x) 自动化测试启动器（H5 / 微信小程序）
 *
 * 为什么需要这个文件：HBuilderX 插件（hbuilderx-for-uniapp-test）运行测试时，会在进程外
 * 补齐 UNI_CLI_PATH / UNI_PLATFORM / UNI_AUTOMATOR_CONFIG 等环境变量再调 jest；
 * 本项目是 HBuilderX 工程（无 @dcloudio 本地依赖），直接在命令行跑 jest 拿不到这些变量，
 * 所以在此复刻同样的变量注入，再拉起项目内的 jest。
 *
 * 用法：
 *   npm run test:web                                   # Chrome（默认）
 *   npm run test:web -- --browser Safari               # 需先装 playwright 浏览器内核（当前环境未装）
 *   npm run test:web -- --testcaseFile pages/index/index.test.js
 *   npm run test:mp-weixin
 *
 * 依赖：项目内仅需 jest + jest-environment-node（devDependencies）；
 * 编译器与 @dcloudio/uni-automator 复用 HBuilderX 安装目录（默认 D:/HBuilderX）。
 */
const { spawn } = require('child_process')
const fs = require('fs')
const path = require('path')

const PROJECT_ROOT = path.resolve(__dirname, '..')
const HX_ROOT = process.env.HBUILDERX_HOME
if (!HX_ROOT) {
	console.error('[uni-auto-test] 未设置环境变量 HBUILDERX_HOME。')
	console.error('[uni-auto-test] 请设置 HBUILDERX_HOME 指向 HBuilderX 安装目录（如 /opt/HBuilderX 或 ~/HBuilderX），然后再运行测试。')
	process.exit(1)
}
const HX_PLUGINS = path.join(HX_ROOT, 'plugins')
const UNI_CLI_VITE = path.join(HX_PLUGINS, 'uniapp-cli-vite')

function readArg(name, fallback) {
	const hit = process.argv.slice(2).find((item) => item.indexOf('--' + name + '=') === 0)
	if (hit) return hit.slice(name.length + 3)
	const idx = process.argv.indexOf('--' + name)
	if (idx >= 0 && process.argv[idx + 1] && process.argv[idx + 1].indexOf('--') !== 0) {
		return process.argv[idx + 1]
	}
	return fallback
}

/** web / mp-weixin */
const platform = readArg('platform', 'web')
/** Chrome（默认）/ Safari / Firefox */
const browser = String(readArg('browser', 'Chrome')).toLowerCase()
const testcaseFile = readArg('testcaseFile', '')

const BROWSER_MAP = {
	chrome: 'chromium',
	chromium: 'chromium',
	safari: 'webkit',
	webkit: 'webkit',
	firefox: 'firefox'
}

if (!fs.existsSync(UNI_CLI_VITE)) {
	console.error('[uni-auto-test] 未找到 HBuilderX 编译器插件：' + UNI_CLI_VITE)
	console.error('[uni-auto-test] 请检查 HBUILDERX_HOME 指向的目录是否包含 plugins/uniapp-cli-vite。')
	process.exit(1)
}

const jestBin = path.join(PROJECT_ROOT, 'node_modules', 'jest', 'bin', 'jest.js')
if (!fs.existsSync(jestBin)) {
	console.error('[uni-auto-test] 缺少 jest，先安装依赖：')
	console.error('  cd ZWXC-Star')
	console.error('  npm i -D jest@27.5.1 jest-environment-node@27.5.1 playwright@1.66.1 --registry=https://registry.npmmirror.com')
	process.exit(1)
}

let hxVersion = ''
try {
	const cliPkg = JSON.parse(fs.readFileSync(path.join(UNI_CLI_VITE, 'package.json'), 'utf8'))
	hxVersion = String(cliPkg.version || '')
} catch (e) {
	hxVersion = ''
}

const env = Object.assign({}, process.env, {
	UNI_PLATFORM: platform === 'mp-weixin' ? 'mp-weixin' : 'h5',
	UNI_CLI_PATH: UNI_CLI_VITE,
	UNI_HBUILDERX_PLUGINS: HX_PLUGINS,
	UNI_NODE_PATH: path.join(HX_PLUGINS, 'node', 'node.exe'),
	UNI_NPM_PATH: path.join(HX_PLUGINS, 'npm', 'npm'),
	UNI_AUTOMATOR_CONFIG: path.join(PROJECT_ROOT, 'env.js'),
	HX_Version: hxVersion,
	uniTestProjectName: path.basename(PROJECT_ROOT),
	NO_COLOR: 'true'
})

// uni-app x 工程：显式声明 UTS 平台，编译器按 web / 小程序分流
if (platform === 'web') {
	env.UNI_UTS_PLATFORM = 'web'
} else if (platform === 'mp-weixin') {
	env.UNI_UTS_PLATFORM = 'mp-weixin'
}

if (platform === 'web') {
	env.BROWSER = BROWSER_MAP[browser] || 'chromium'
}

const args = [jestBin, '-i', '--forceExit']
if (testcaseFile) args.push('--testPathPattern', testcaseFile.replace(/\\/g, '/'))

// 优先用 HBuilderX 内置 Node（v22）跑 jest：系统 Node 版本过新时 jest 27 兼容性更差，
// HBuilderX 插件默认也是用内置 Node 运行测试。
const hxNode = path.join(HX_PLUGINS, 'node', 'node.exe')
const nodeBin = fs.existsSync(hxNode) ? hxNode : process.execPath

const child = spawn(nodeBin, args, { cwd: PROJECT_ROOT, env: env, stdio: 'inherit' })
child.on('exit', (code) => process.exit(code === null ? 1 : code))

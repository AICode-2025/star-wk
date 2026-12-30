#!/usr/bin/env node
/**
 * 一劳永逸封装：发行微信小程序 build 产物。
 *
 * 固化两个参数，避免每次靠人记：
 *   1. --appid wxec8fe618e6d870ab（否则产物 project.config.json 回退为 touristappid，
 *      开发者工具报「不存在此 AppID」无法预览上传）。
 *   2. 编译前先跑 check:manifest，拦截 manifest 被 HBuilderX 回写 null 的情况。
 *
 * 用法：npm run build:mp-weixin
 * 环境：HBuilderX CLI 固定路径 D:\HBuilderX\cli.exe（缺失则报错停手）。
 */
const { spawnSync } = require('child_process')
const fs = require('fs')
const path = require('path')

const CLI = 'D:\\HBuilderX\\cli.exe'
const PROJECT = path.resolve(__dirname, '..')
const APPID = 'wxec8fe618e6d870ab'

// 步骤 1：编译前校验 manifest
const check = spawnSync(process.execPath, [path.join(PROJECT, 'scripts', 'check-manifest.js')], { stdio: 'inherit' })
if (check.status !== 0) {
	console.error('[build:mp-weixin] 前置校验未通过，终止发版。')
	process.exit(check.status || 1)
}

// 步骤 2：确认 HBuilderX CLI 存在
if (!fs.existsSync(CLI)) {
	console.error('[build:mp-weixin] 未找到 HBuilderX CLI: ' + CLI)
	console.error('[build:mp-weixin] 请确认 HBuilderX 安装路径，或改用 HBuilderX IDE 界面发行。')
	process.exit(1)
}

// 步骤 3：调用 CLI 发行（固化 appid）
console.log('[build:mp-weixin] 调用 HBuilderX CLI 发行 mp-weixin，appid = ' + APPID)
const r = spawnSync(CLI, [
	'publish', 'mp-weixin',
	'--project', PROJECT,
	'--appid', APPID
], { stdio: 'inherit' })

if (r.status !== 0) {
	console.error('[build:mp-weixin] 发行失败，退出码 ' + r.status)
	process.exit(r.status || 1)
}
console.log('[build:mp-weixin] 完成。产物：unpackage/dist/build/mp-weixin')

#!/usr/bin/env node
/**
 * 校验 ZWXC-Star/manifest.json 的 mp-weixin.appid 未被回写为 null。
 *
 * 背景：HBuilderX 以「未配 AppID 模式」启动时会把 mp-weixin.appid 回写成 null，
 * 导致微信小程序无法预览/上传（2026-12-30 踩坑）。
 * 本脚本在发版/编译前强制拦截：发现 null 直接非零退出，不进入后续步骤。
 *
 * 用法：node scripts/check-manifest.js
 * 退出码：0 = 通过；1 = appid 缺失/为 null/非法。
 */
const fs = require('fs')
const path = require('path')

const MANIFEST = path.resolve(__dirname, '..', 'manifest.json')
const EXPECTED_APPID = 'wxec8fe618e6d870ab'

function stripJsonComments(text) {
	// manifest.json 含 /* ... */ 注释，JSON.parse 前先剥掉
	return text.replace(/\/\*[\s\S]*?\*\//g, '')
}

function fail(msg) {
	console.error('[check:manifest] FAIL: ' + msg)
	console.error('[check:manifest] 期望 mp-weixin.appid = ' + EXPECTED_APPID)
	console.error('[check:manifest] 提示：若被 HBuilderX 回写为 null，请打开 manifest.json 微信小程序界面重新填入 AppID 后再发版。')
	process.exit(1)
}

let raw
try {
	raw = fs.readFileSync(MANIFEST, 'utf8')
} catch (e) {
	fail('无法读取 manifest.json: ' + e.message)
}

let manifest
try {
	manifest = JSON.parse(stripJsonComments(raw))
} catch (e) {
	fail('manifest.json 解析失败（注释剥离后仍非法）: ' + e.message)
}

const mp = manifest['mp-weixin']
if (!mp) fail('manifest.json 缺少 mp-weixin 节点')
if (typeof mp.appid !== 'string' || mp.appid === '') fail('mp-weixin.appid 为空/缺失')
if (mp.appid === null) fail('mp-weixin.appid 被回写为 null')
if (mp.appid !== EXPECTED_APPID) fail('mp-weixin.appid = "' + mp.appid + '"，与既定值 "' + EXPECTED_APPID + '" 不一致')

const lazy = mp['lazyCodeLoading']
if (lazy !== 'requiredComponents') {
	console.warn('[check:manifest] WARN: mp-weixin.lazyCodeLoading = "' + lazy + '"，未开启组件按需注入（微信代码质量要求 requiredComponents）')
}

console.log('[check:manifest] PASS: mp-weixin.appid = ' + mp.appid + ', lazyCodeLoading = ' + lazy)

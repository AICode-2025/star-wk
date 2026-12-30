#!/usr/bin/env node
/**
 * 清理 mp-weixin 的 dev 产物目录。
 *
 * 背景：uni-app dev 增量编译不会清理「已删除源文件」对应的旧产物，
 * 导致删除 api/xxx.ts 后，unpackage/dist/dev/mp-weixin/api/xxx.js 仍残留，
 * 被微信开发者工具「代码质量」判为「主包未使用文件」（2026-12-30 踩坑）。
 *
 * 用法：删源文件后跑一次  npm run clean:dev
 * 然后重新编译 dev（开发者工具打开 dev 目录会自动重编）。
 */
const fs = require('fs')
const path = require('path')

const DEV_DIR = path.resolve(__dirname, '..', 'unpackage', 'dist', 'dev', 'mp-weixin')

if (!fs.existsSync(DEV_DIR)) {
	console.log('[clean:dev] dev 产物不存在（可能已清理或从未编译），跳过: ' + DEV_DIR)
	process.exit(0)
}

fs.rmSync(DEV_DIR, { recursive: true, force: true })
console.log('[clean:dev] 已清理 dev 产物: ' + DEV_DIR)
console.log('[clean:dev] 下次开发者工具打开该目录会自动从干净状态重编。')

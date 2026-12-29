import { readFileSync } from 'node:fs'
import { fileURLToPath, URL } from 'node:url'
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

const adminPackage = JSON.parse(
  readFileSync(new URL('./package.json', import.meta.url), 'utf-8'),
) as { version: string }

/** 读取契约文件头 info.version，避免界面硬编码契约版本 */
function readContractInfoVersion(fileUrl: URL): string {
  const lines = readFileSync(fileUrl, 'utf-8').split(/\r?\n/)
  const infoIndex = lines.findIndex((line) => line.trimEnd() === 'info:')
  if (infoIndex < 0) throw new Error(`契约文件缺少 info 段：${fileUrl.pathname}`)
  for (let index = infoIndex + 1; index < lines.length; index += 1) {
    const line = lines[index]
    if (line && !/^\s/.test(line)) break
    const match = /^\s+version:\s*['"]?([^'"\s]+)/.exec(line)
    if (match) return match[1]
  }
  throw new Error(`契约文件缺少 info.version：${fileUrl.pathname}`)
}

export default defineConfig({
  // 生产环境部署在 https://wk.zwxc.cc/admin/ 子路径，静态资源与路由统一使用该前缀
  base: '/admin/',
  plugins: [vue()],
  define: {
    // 版本号唯一来源：管理端取 admin/package.json，契约版本取 contracts/admin.yaml
    __APP_VERSION__: JSON.stringify(adminPackage.version),
    __ADMIN_CONTRACT_VERSION__: JSON.stringify(
      readContractInfoVersion(new URL('../contracts/admin.yaml', import.meta.url)),
    ),
  },
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
    },
  },
  server: {
    host: '127.0.0.1',
    port: 5173,
    proxy: {
      // 开发期代理到本地 ThinkPHP 后端（php think run 默认 8899）
      '/adminapi': {
        target: 'http://127.0.0.1:8899',
        changeOrigin: true,
      },
      // Python 内容后端（BullFlow 内容接口）监听本地 8020
      '/api/v1': {
        target: 'http://127.0.0.1:8020',
        changeOrigin: true,
      },
    },
  },
  preview: {
    host: '127.0.0.1',
    port: 4173,
  },
  build: {
    // Element Plus 为全量引入（Q-01 明确不引入自动导入插件），单独分包后体积仍大但可长期缓存；
    // 业务主包保持轻量，echarts 独立成块且仅随工作台/报表路由懒加载。
    chunkSizeWarningLimit: 1200,
    rollupOptions: {
      output: {
        manualChunks(id: string) {
          if (!id.includes('node_modules')) return undefined
          if (id.includes('echarts') || id.includes('zrender')) return 'echarts'
          if (id.includes('element-plus') || id.includes('@element-plus')) return 'element-plus'
          if (id.includes('vue') || id.includes('pinia')) return 'vue-vendor'
          return undefined
        },
      },
    },
  },
})

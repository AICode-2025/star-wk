import { fileURLToPath, URL } from 'node:url'
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

export default defineConfig({
  // 生产环境部署在 https://wk.zwxc.cc/admin/ 子路径，静态资源与路由统一使用该前缀
  base: '/admin/',
  plugins: [vue()],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
    },
  },
  server: {
    host: '127.0.0.1',
    port: 5173,
    proxy: {
      // 阶段 0 仅占位：后续新后端 /adminapi 监听本地 8899
      '/adminapi': {
        target: 'http://127.0.0.1:8899',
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

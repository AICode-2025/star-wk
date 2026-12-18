<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { Search } from '@element-plus/icons-vue'
import { adminModules } from '@/router/modules'
import { useUserStore } from '@/stores'

/** 顶栏 ⌘K 菜单搜索：仅检索本地路由与菜单，不检索业务数据 */
const open = defineModel<boolean>({ default: false })

interface SearchItem {
  path: string
  title: string
  group: string
  keywords: string
}

const router = useRouter()
const userStore = useUserStore()
const keyword = ref('')
const activeIndex = ref(0)
const inputRef = ref<HTMLInputElement | null>(null)

const items = computed<SearchItem[]>(() => {
  const seen = new Set<string>()
  const list: SearchItem[] = []
  for (const record of router.getRoutes()) {
    const title = typeof record.meta.title === 'string' ? record.meta.title : ''
    if (!title || record.meta.public || record.path.includes(':')) continue
    const permission = record.meta.permission as string | string[] | undefined
    if (permission && !userStore.hasPermission(permission)) continue
    if (seen.has(record.path)) continue
    seen.add(record.path)
    const modulePath = typeof record.meta.module === 'string' ? record.meta.module : record.path
    const mod = adminModules.find((item) => item.path === modulePath)
    const group = mod?.title ?? '工作台'
    const child = mod?.children?.find((sub) => sub.path === record.path)
    const features = [...(mod?.features ?? []), ...(child?.features ?? [])].join(' ')
    list.push({
      path: record.path,
      title,
      group,
      keywords: `${title} ${group} ${record.path} ${features}`.toLowerCase(),
    })
  }
  return list
})

const filtered = computed<SearchItem[]>(() => {
  const tokens = keyword.value.trim().toLowerCase().split(/\s+/).filter(Boolean)
  if (tokens.length === 0) return items.value
  return items.value.filter((item) => tokens.every((token) => item.keywords.includes(token)))
})

watch(open, async (visible) => {
  if (!visible) return
  keyword.value = ''
  activeIndex.value = 0
  await nextTick()
  inputRef.value?.focus()
})

watch(keyword, () => {
  activeIndex.value = 0
})

function close(): void {
  open.value = false
}

function select(item: SearchItem): void {
  open.value = false
  if (router.currentRoute.value.path !== item.path) void router.push(item.path)
}

function move(step: number): void {
  const total = filtered.value.length
  if (total === 0) return
  activeIndex.value = (activeIndex.value + step + total) % total
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'ArrowDown') {
    event.preventDefault()
    move(1)
  } else if (event.key === 'ArrowUp') {
    event.preventDefault()
    move(-1)
  } else if (event.key === 'Enter') {
    event.preventDefault()
    const item = filtered.value[activeIndex.value]
    if (item) select(item)
  } else if (event.key === 'Escape') {
    event.preventDefault()
    close()
  }
}
</script>

<template>
  <Teleport to="body">
    <div v-if="open" class="ms-mask" @mousedown.self="close">
      <div class="ms-panel" role="dialog" aria-label="菜单搜索">
        <div class="ms-head">
          <el-icon class="ms-icon"><Search /></el-icon>
          <input
            ref="inputRef"
            v-model="keyword"
            class="ms-input"
            type="text"
            placeholder="搜索页面或功能，↑↓ 选择，Enter 跳转"
            autocomplete="off"
            @keydown="onKeydown"
          />
          <kbd>Esc</kbd>
        </div>

        <div v-if="filtered.length > 0" class="ms-list" role="listbox">
          <button
            v-for="(item, index) in filtered"
            :key="item.path"
            class="ms-item"
            :class="{ active: index === activeIndex }"
            type="button"
            role="option"
            :aria-selected="index === activeIndex"
            @mouseenter="activeIndex = index"
            @click="select(item)"
          >
            <span class="ms-dot" />
            <span class="ms-title">{{ item.title }}</span>
            <span class="ms-group">{{ item.group }}</span>
            <span class="ms-path">{{ item.path }}</span>
          </button>
        </div>
        <div v-else class="ms-empty">未找到匹配的页面或功能</div>

        <div class="ms-foot">
          <span>仅检索菜单与页面，不检索业务数据</span>
          <span>⌘K / Ctrl K 打开</span>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.ms-mask {
  position: fixed;
  inset: 0;
  z-index: 3000;
  display: flex;
  justify-content: center;
  align-items: flex-start;
  padding: 15vh 16px 0;
  background: rgba(18, 36, 28, 0.32);
  backdrop-filter: blur(2px);
}

.ms-panel {
  width: 100%;
  max-width: 560px;
  overflow: hidden;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
  box-shadow: var(--shadow-modal, 0 24px 64px -24px rgba(18, 36, 28, 0.4));
}

.ms-head {
  display: flex;
  align-items: center;
  gap: 10px;
  height: 50px;
  padding: 0 16px;
  border-bottom: 1px solid var(--line-2);
}

.ms-icon {
  color: var(--muted);
  font-size: 16px;
}

.ms-input {
  flex: 1;
  min-width: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  background: transparent;
  border: 0;
  outline: 0;
}

.ms-input::placeholder {
  color: var(--muted);
}

.ms-head kbd {
  padding: 1px 6px;
  color: var(--muted);
  font-family: var(--font-mono);
  font-size: 10px;
  background: var(--input-alt-bg);
  border: 1px solid var(--line);
  border-radius: 5px;
}

.ms-list {
  max-height: 340px;
  padding: 8px;
  overflow-y: auto;
}

.ms-item {
  position: relative;
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  height: 38px;
  padding: 0 12px;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  text-align: left;
  background: transparent;
  border: 0;
  border-radius: var(--radius-md);
  cursor: pointer;
}

.ms-item.active {
  color: var(--primary-deep);
  background: var(--primary-soft);
}

.ms-item.active::before {
  position: absolute;
  top: 9px;
  bottom: 9px;
  left: 0;
  width: 2px;
  content: '';
  background: var(--gold);
  border-radius: 2px;
}

.ms-dot {
  flex: 0 0 5px;
  width: 5px;
  height: 5px;
  background: var(--line);
  border-radius: 50%;
}

.ms-item.active .ms-dot {
  background: var(--gold);
}

.ms-title {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
}

.ms-item.active .ms-title {
  color: var(--primary-deep);
}

.ms-group {
  padding: 1px 6px;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-pill);
}

.ms-path {
  margin-left: auto;
  color: var(--muted);
  font-family: var(--font-mono);
  font-size: 11px;
}

.ms-empty {
  padding: 28px 16px;
  color: var(--muted);
  font-size: var(--font-size-sm);
  text-align: center;
}

.ms-foot {
  display: flex;
  justify-content: space-between;
  padding: 9px 16px;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  background: var(--panel-2);
  border-top: 1px solid var(--line-2);
}
</style>
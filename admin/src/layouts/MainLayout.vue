<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch, type Component } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  ArrowDown,
  ArrowRight,
  Bell,
  CircleClose,
  Close,
  Collection,
  DataAnalysis,
  Document,
  Expand,
  Files,
  Fold,
  FolderOpened,
  FullScreen,
  Grid,
  Menu,
  Odometer,
  PriceTag,
  Promotion,
  QuestionFilled,
  Refresh,
  Search,
  Setting,
  ShoppingCart,
  SwitchButton,
  User,
} from '@element-plus/icons-vue'
import { ElMessage } from 'element-plus'
import { adminModules, type AdminModule, type AdminSubMenu } from '@/router/modules'
import { useAppStore, useTabsStore, useUserStore } from '@/stores'
import type { TabView } from '@/stores/tabs'
import { useIsMobile } from '@/composables/useIsMobile'
import MenuSearch from '@/components/MenuSearch.vue'

const iconMap: Record<string, Component> = {
  Odometer,
  Files,
  Document,
  User,
  ShoppingCart,
  Promotion,
  Collection,
  DataAnalysis,
  Setting,
  Grid,
  FolderOpened,
  PriceTag,
}

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()
const appStore = useAppStore()
const tabsStore = useTabsStore()

/** 版本号由 vite.config.ts 注入，界面不硬编码版本字面量 */
const appVersion = __APP_VERSION__
const adminContractVersion = __ADMIN_CONTRACT_VERSION__

const currentTitle = computed(() => route.meta.title ?? '')
const avatarText = computed(() => userStore.displayName.slice(0, 1) || '星')
const roleText = computed(() => userStore.roleNames.join(' / ') || '管理员')

const visibleSubs = (item: AdminModule): AdminSubMenu[] =>
  (item.children ?? []).filter((sub) => !sub.permission || userStore.hasPermission(sub.permission))

const visibleModules = computed<AdminModule[]>(() =>
  adminModules.filter((item) => {
    if ((item.children?.length ?? 0) > 0) return visibleSubs(item).length > 0
    return !item.permission || userStore.hasPermission(item.permission)
  }),
)

/* ---------- 响应式：移动端抽屉侧栏 + 底部功能菜单（断点 900px） ---------- */

const isMobile = useIsMobile()
const mobileNavOpen = ref(false)
const mobileMoreOpen = ref(false)

interface MobileTab {
  key: string
  label: string
  icon: string
  /** 一级菜单路径，用于沿用 visibleModules 的现有权限过滤 */
  modulePath: string
  /** 底部短名落点 */
  path: string
  /** 高亮匹配前缀 */
  prefixes: string[]
}

const MOBILE_TABS: MobileTab[] = [
  { key: 'dashboard', label: '工作台', icon: 'Odometer', modulePath: '/dashboard', path: '/dashboard', prefixes: ['/dashboard'] },
  {
    key: 'resources',
    label: '资源',
    icon: 'Files',
    modulePath: '/resources',
    path: '/resources',
    prefixes: ['/resources', '/import-convert', '/categories', '/tags'],
  },
  {
    key: 'trade',
    label: '交易',
    icon: 'ShoppingCart',
    modulePath: '/trade',
    path: '/trade/orders',
    prefixes: ['/trade', '/finance', '/system/payment-configs'],
  },
  {
    key: 'publish',
    label: '渠道',
    icon: 'Promotion',
    modulePath: '/publish',
    path: '/publish',
    prefixes: ['/publish', '/channel-visibility'],
  },
]

interface MobileMoreEntryConfig {
  modulePath: string
  label: string
  icon: string
  /** 指定二级菜单标题；缺省取该模块第一个可见二级菜单 */
  subTitle?: string
}

const MOBILE_MORE_ENTRIES: MobileMoreEntryConfig[] = [
  { modulePath: '/resources', subTitle: '导入与转换', label: '导入与转换', icon: 'Files' },
  { modulePath: '/resources', subTitle: '素材分类', label: '素材分类', icon: 'FolderOpened' },
  { modulePath: '/resources', subTitle: '素材标签', label: '素材标签', icon: 'PriceTag' },
  { modulePath: '/articles', label: '资讯中心', icon: 'Document' },
  { modulePath: '/members', label: '会员中心', icon: 'User' },
  { modulePath: '/copyright', label: '合规巡检', icon: 'Collection' },
  { modulePath: '/reports', label: '数据报表', icon: 'DataAnalysis' },
  { modulePath: '/system', label: '系统设置', icon: 'Setting' },
]

interface MobileMoreEntry {
  label: string
  icon: string
  path: string
}

const mobileTabs = computed(() =>
  MOBILE_TABS.filter((tab) => visibleModules.value.some((item) => item.path === tab.modulePath)),
)

/** 「更多」面板：沿用现有菜单可见性与权限判断，不新增权限逻辑 */
const mobileMoreEntries = computed<MobileMoreEntry[]>(() => {
  const result: MobileMoreEntry[] = []
  MOBILE_MORE_ENTRIES.forEach((entry) => {
    const module = visibleModules.value.find((item) => item.path === entry.modulePath)
    if (!module) return
    const subs = visibleSubs(module)
    if (entry.subTitle) {
      const sub = subs.find((item) => item.title === entry.subTitle)
      if (sub) result.push({ label: entry.label, icon: entry.icon, path: sub.path })
      return
    }
    result.push({ label: entry.label, icon: entry.icon, path: subs[0]?.path ?? module.path })
  })
  return result
})

const activeMobileTab = computed(() => {
  const tab = mobileTabs.value.find((item) =>
    item.prefixes.some((prefix) => route.path === prefix || route.path.startsWith(`${prefix}/`)),
  )
  if (tab) return tab.key
  const matched = mobileMoreEntries.value.some(
    (entry) => route.path === entry.path || route.path.startsWith(`${entry.path}/`),
  )
  return matched ? 'more' : ''
})

function closeMobileOverlays(): void {
  mobileNavOpen.value = false
  mobileMoreOpen.value = false
}

function openMobileMore(): void {
  mobileNavOpen.value = false
  mobileMoreOpen.value = !mobileMoreOpen.value
}

function goMobileTab(tab: MobileTab): void {
  closeMobileOverlays()
  goModule(tab.path)
}

function goMoreEntry(entry: MobileMoreEntry): void {
  closeMobileOverlays()
  goModule(entry.path)
}

const activeModulePath = computed(() => {
  if (typeof route.meta.module === 'string') return route.meta.module
  const matched = adminModules.find(
    (item) =>
      route.path === item.path ||
      (item.children ?? []).some(
        (sub) => route.path === sub.path || route.path.startsWith(`${sub.path}/`),
      ),
  )
  return matched?.path ?? route.path
})

const activeModule = computed(() => adminModules.find((item) => item.path === activeModulePath.value))
const currentGroup = computed(() => {
  const menu = activeModule.value
  if (!menu || menu.title === currentTitle.value) return ''
  return menu.title
})

const allSubPaths = adminModules.flatMap((item) => (item.children ?? []).map((sub) => sub.path))
function isSubActive(subPath: string): boolean {
  const matched = allSubPaths.filter(
    (path) => route.path === path || route.path.startsWith(`${path}/`),
  )
  if (matched.length === 0) return false
  const longest = matched.reduce((current, path) => (path.length > current.length ? path : current))
  return subPath === longest
}

/** 当前激活模块默认展开；其它按用户手动折叠状态 */
const openSubs = ref<Record<string, boolean>>({})
function isOpen(path: string): boolean {
  if (openSubs.value[path] !== undefined) return openSubs.value[path]
  return activeModulePath.value === path
}
function toggleOpen(path: string): void {
  openSubs.value[path] = !isOpen(path)
}

/** 桌面端按用户偏好收起；移动端抽屉内始终展开（完整菜单） */
const collapsed = computed(() => appStore.sidebarCollapsed && !isMobile.value)

function goFirstVisible(item: AdminModule): void {
  const target = visibleSubs(item)[0]?.path ?? item.path
  goModule(target)
}

function handleModuleClick(item: AdminModule): void {
  if (item.disabled) return
  const hasSubs = !collapsed.value && visibleSubs(item).length > 0
  if (hasSubs) {
    toggleOpen(item.path)
    return
  }
  goFirstVisible(item)
}

function goModule(path: string): void {
  closeMobileOverlays()
  if (route.path !== path) void router.push(path)
}

function goSub(path: string): void {
  closeMobileOverlays()
  void router.push(path)
}

/* ---------- 顶栏：⌘K 菜单搜索 / 刷新当前页 / 全屏 ---------- */

const searchOpen = ref(false)
/** 每个页签独立的刷新版本号：只重建被刷新的页面，不影响其它页签的 keep-alive 缓存 */
const refreshVersions = ref<Record<string, number>>({})
function viewKey(path: string, fullPath: string): string {
  return `${fullPath}::${refreshVersions.value[path] ?? 0}`
}
const isFullscreen = ref(false)

function onGlobalKeydown(event: KeyboardEvent): void {
  if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
    event.preventDefault()
    searchOpen.value = true
  }
  if (event.key === 'Escape') closeMobileOverlays()
}

function syncFullscreen(): void {
  isFullscreen.value = Boolean(document.fullscreenElement)
}

async function toggleFullscreen(): Promise<void> {
  try {
    if (document.fullscreenElement) await document.exitFullscreen()
    else await document.documentElement.requestFullscreen()
  } catch {
    ElMessage.warning('当前浏览器不支持全屏')
  }
}

/* ---------- 多页签：打开 / 切换 / 关闭 / 右键菜单 / 刷新 ---------- */

const tabsEl = ref<HTMLElement | null>(null)
const tabMenu = ref<{ visible: boolean; x: number; y: number; path: string }>({
  visible: false,
  x: 0,
  y: 0,
  path: '',
})

const tabMenuTarget = computed<TabView | undefined>(() =>
  tabsStore.tabs.find((tab) => tab.path === tabMenu.value.path),
)
const tabMenuIsCurrent = computed(() => tabMenu.value.path === route.path)

function closeTabMenu(): void {
  tabMenu.value.visible = false
}

function openTabMenu(event: MouseEvent, path: string): void {
  tabMenu.value = {
    visible: true,
    x: Math.min(event.clientX, window.innerWidth - 168),
    y: Math.min(event.clientY, window.innerHeight - 180),
    path,
  }
}

function activateTab(tab: TabView): void {
  if (route.path !== tab.path) void router.push(tab.fullPath)
}

function closeTab(path: string): void {
  closeTabMenu()
  const index = tabsStore.tabs.findIndex((tab) => tab.path === path)
  if (index < 0) return
  const wasActive = route.path === path
  if (!tabsStore.closeTab(path)) return
  if (wasActive) {
    const next = tabsStore.tabs[index] ?? tabsStore.tabs[index - 1] ?? tabsStore.tabs[0]
    void router.push(next ? next.fullPath : '/dashboard')
  }
}

function closeOtherTabs(path: string): void {
  closeTabMenu()
  tabsStore.closeOthers(path)
  const target = tabsStore.tabs.find((tab) => tab.path === path)
  if (route.path !== path) void router.push(target ? target.fullPath : '/dashboard')
}

function closeAllTabs(): void {
  closeTabMenu()
  tabsStore.closeAll()
  const first = tabsStore.tabs[0]
  if (!first || route.path !== first.path) void router.push(first ? first.fullPath : '/dashboard')
}

/** 刷新当前页：临时把组件名从 keep-alive include 移除以丢弃旧缓存，再重建实例 */
async function refreshCurrent(): Promise<void> {
  closeTabMenu()
  const path = route.path
  const name = tabsStore.tabs.find((tab) => tab.path === path)?.cacheName
  if (name) {
    tabsStore.setCacheExcluded(name, true)
    await nextTick()
    tabsStore.setCacheExcluded(name, false)
  }
  refreshVersions.value = { ...refreshVersions.value, [path]: (refreshVersions.value[path] ?? 0) + 1 }
  await nextTick()
}

watch(
  () => route.path,
  async () => {
    closeMobileOverlays()
    closeTabMenu()
    await nextTick()
    tabsEl.value?.querySelector<HTMLElement>('.tab-chip.active')?.scrollIntoView({
      inline: 'nearest',
      block: 'nearest',
    })
  },
)

/** 视口回到桌面端时收起移动端浮层，避免残留遮罩 */
watch(isMobile, (value) => {
  if (!value) closeMobileOverlays()
})

onMounted(() => {
  window.addEventListener('keydown', onGlobalKeydown)
  document.addEventListener('click', closeTabMenu)
  document.addEventListener('fullscreenchange', syncFullscreen)
  syncFullscreen()
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onGlobalKeydown)
  document.removeEventListener('click', closeTabMenu)
  document.removeEventListener('fullscreenchange', syncFullscreen)
})

async function handleLogout(): Promise<void> {
  await userStore.logout()
  tabsStore.reset()
  ElMessage.success('已退出登录')
  await router.replace('/login')
}
</script>

<template>
  <div class="layout" :class="{ 'is-collapsed': collapsed, 'mobile-nav-open': mobileNavOpen }">
    <div class="route-progress" :class="appStore.routePhase" />
    <aside class="sidebar" :aria-hidden="isMobile && !mobileNavOpen">
      <div class="brand">
        <div class="brand-mark">星</div>
        <div v-if="!collapsed" class="brand-text">
          <span class="brand-name">{{ appStore.siteTitle }}</span>
          <span class="brand-sub">管理后台</span>
        </div>
      </div>
      <button
        v-if="isMobile"
        class="icon-btn drawer-close"
        type="button"
        aria-label="关闭菜单"
        @click="mobileNavOpen = false"
      >
        <el-icon><Close /></el-icon>
      </button>

      <nav class="nav">
        <template v-for="item in visibleModules" :key="item.path">
          <button
            class="nav-item"
            :class="{
              active: activeModulePath === item.path,
              parent: visibleSubs(item).length > 0,
              disabled: item.disabled,
            }"
            type="button"
            :disabled="item.disabled"
            :title="item.disabled ? `${item.title}（规划中）` : collapsed ? item.title : undefined"
            @click="handleModuleClick(item)"
          >
            <el-icon class="nav-icon"><component :is="iconMap[item.icon]" /></el-icon>
            <span v-if="!collapsed" class="nav-text">{{ item.title }}</span>
            <span v-if="!collapsed && item.disabled" class="nav-badge">规划中</span>
            <el-icon
              v-if="!collapsed && !item.disabled && visibleSubs(item).length > 0"
              class="nav-caret"
            >
              <ArrowDown v-if="isOpen(item.path)" />
              <ArrowRight v-else />
            </el-icon>
          </button>
          <div
            v-if="!collapsed && !item.disabled && visibleSubs(item).length > 0 && isOpen(item.path)"
            class="nav-sub"
          >
            <button
              v-for="sub in visibleSubs(item)"
              :key="sub.path"
              class="nav-sub-item"
              :class="{ active: isSubActive(sub.path) }"
              type="button"
              @click.stop="goSub(sub.path)"
            >
              {{ sub.title }}
            </button>
          </div>
        </template>
      </nav>

      <div class="side-foot">
        <div class="side-user">
          <span class="avatar avatar-sm">{{ avatarText }}</span>
          <div v-if="!collapsed" class="nm">
            <b>{{ userStore.displayName || '管理员' }}</b>
            <span>{{ roleText }}</span>
          </div>
        </div>
        <button v-if="isMobile" class="drawer-logout" type="button" @click="handleLogout">
          <el-icon><SwitchButton /></el-icon>
          退出登录
        </button>
      </div>
    </aside>

    <div class="shell">
      <header class="topbar">
        <button
          v-if="isMobile"
          class="icon-btn mobile-menu-btn"
          type="button"
          aria-label="打开菜单"
          @click="mobileNavOpen = true"
        >
          <el-icon><Menu /></el-icon>
        </button>
        <button
          class="icon-btn collapse-btn"
          type="button"
          :title="collapsed ? '展开侧栏' : '折叠侧栏'"
          @click="appStore.toggleSidebar()"
        >
          <el-icon><Expand v-if="collapsed" /><Fold v-else /></el-icon>
        </button>
        <div class="mobile-title">{{ currentTitle }}</div>
        <div class="crumb">
          <span class="crumb-root">星辰微库</span>
          <template v-if="currentGroup">
            <span class="sep">/</span>
            <span>{{ currentGroup }}</span>
          </template>
          <span class="sep">/</span>
          <b>{{ currentTitle }}</b>
        </div>
        <div class="cmdbar">
          <button class="cmd-trigger" type="button" title="搜索菜单（⌘K / Ctrl K）" @click="searchOpen = true">
            <el-icon><Search /></el-icon>
            <span class="cmd-placeholder">搜索页面、功能</span>
            <kbd>⌘K</kbd>
          </button>
        </div>
        <div class="top-actions">
          <button class="icon-btn" type="button" title="刷新当前页" @click="refreshCurrent">
            <el-icon><Refresh /></el-icon>
          </button>
          <button
            class="icon-btn"
            type="button"
            :title="isFullscreen ? '退出全屏' : '全屏'"
            @click="toggleFullscreen"
          >
            <el-icon><FullScreen /></el-icon>
          </button>
          <button class="icon-btn" type="button" title="通知（占位）">
            <el-icon><Bell /></el-icon>
          </button>
          <button class="icon-btn" type="button" title="帮助（占位）">
            <el-icon><QuestionFilled /></el-icon>
          </button>
          <span class="avatar">{{ avatarText }}</span>
          <div class="top-user">
            <b>{{ userStore.displayName || '管理员' }}</b>
            <span>{{ roleText }}</span>
          </div>
          <el-button text size="small" @click="handleLogout">
            <el-icon class="logout-icon"><SwitchButton /></el-icon>
            退出
          </el-button>
        </div>
        <span v-if="isMobile" class="avatar mobile-avatar">{{ avatarText }}</span>
      </header>

      <div class="tabs-bar">
        <div ref="tabsEl" class="tabs-scroll">
          <button
            v-for="tab in tabsStore.tabs"
            :key="tab.path"
            class="tab-chip"
            :class="{ active: route.path === tab.path, affix: tab.affix }"
            type="button"
            :title="tab.title"
            @click="activateTab(tab)"
            @contextmenu.prevent="openTabMenu($event, tab.path)"
          >
            <span class="tab-title">{{ tab.title }}</span>
            <el-icon
              v-if="!tab.affix"
              class="tab-close"
              title="关闭"
              @click.stop="closeTab(tab.path)"
            >
              <Close />
            </el-icon>
          </button>
        </div>
        <div class="tabs-tools">
          <button class="tab-tool" type="button" title="刷新当前页" @click="refreshCurrent">
            <el-icon><Refresh /></el-icon>
          </button>
          <button
            class="tab-tool"
            type="button"
            title="关闭其他页签"
            @click="closeOtherTabs(route.path)"
          >
            <el-icon><CircleClose /></el-icon>
          </button>
        </div>
      </div>

      <main class="view">
        <router-view v-slot="{ Component, route: viewRoute }">
          <transition name="page-fade" mode="out-in">
            <keep-alive :include="tabsStore.cachedNames">
              <component
                :is="Component"
                :key="viewKey(viewRoute.path, viewRoute.fullPath)"
                v-if="Component"
              />
            </keep-alive>
          </transition>
        </router-view>
      </main>

      <footer class="statusbar">
        <span class="dot-live" />
        <span>阶段 3 · 管理后台</span>
        <span class="spacer" />
        <span>v{{ appVersion }}</span>
        <span>API {{ adminContractVersion }}</span>
      </footer>
    </div>

    <div
      class="nav-mask"
      :class="{ show: mobileNavOpen || mobileMoreOpen }"
      aria-hidden="true"
      @click="closeMobileOverlays"
    />

    <nav v-if="isMobile" class="mobile-tabbar" aria-label="移动端功能菜单">
      <button
        v-for="tab in mobileTabs"
        :key="tab.key"
        class="m-tab"
        :class="{ active: activeMobileTab === tab.key }"
        type="button"
        @click="goMobileTab(tab)"
      >
        <el-icon class="m-tab-icon"><component :is="iconMap[tab.icon]" /></el-icon>
        <span class="m-tab-text">{{ tab.label }}</span>
      </button>
      <button
        class="m-tab"
        :class="{ active: activeMobileTab === 'more' }"
        type="button"
        @click="openMobileMore"
      >
        <el-icon class="m-tab-icon"><Grid /></el-icon>
        <span class="m-tab-text">更多</span>
      </button>
    </nav>

    <div
      v-if="isMobile"
      class="mobile-more"
      :class="{ show: mobileMoreOpen }"
      :aria-hidden="!mobileMoreOpen"
    >
      <div class="mobile-more-head">
        <b>更多功能</b>
        <button class="icon-btn" type="button" aria-label="关闭更多" @click="mobileMoreOpen = false">
          <el-icon><Close /></el-icon>
        </button>
      </div>
      <div class="mobile-more-grid">
        <button
          v-for="entry in mobileMoreEntries"
          :key="entry.label"
          class="more-item"
          type="button"
          @click="goMoreEntry(entry)"
        >
          <span class="more-ico"><el-icon><component :is="iconMap[entry.icon]" /></el-icon></span>
          <span class="more-text">{{ entry.label }}</span>
        </button>
      </div>
    </div>

    <MenuSearch v-model="searchOpen" />

    <Teleport to="body">
      <div
        v-if="tabMenu.visible"
        class="tab-menu"
        :style="{ left: `${tabMenu.x}px`, top: `${tabMenu.y}px` }"
        @click.stop
        @contextmenu.prevent
      >
        <button
          v-if="tabMenuIsCurrent"
          class="tab-menu-item"
          type="button"
          @click="refreshCurrent"
        >
          刷新当前页
        </button>
        <button
          v-if="tabMenuTarget && !tabMenuTarget.affix"
          class="tab-menu-item"
          type="button"
          @click="closeTab(tabMenu.path)"
        >
          关闭当前
        </button>
        <button
          class="tab-menu-item"
          type="button"
          @click="closeOtherTabs(tabMenu.path)"
        >
          关闭其他
        </button>
        <button class="tab-menu-item" type="button" @click="closeAllTabs">关闭全部</button>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
.layout {
  display: flex;
  min-height: 100vh;
  background: var(--bg);
}

.sidebar {
  position: sticky;
  top: 0;
  z-index: var(--z-sidebar);
  display: flex;
  flex: 0 0 var(--sidebar-width);
  flex-direction: column;
  width: var(--sidebar-width);
  height: 100vh;
  padding: 16px 12px 12px;
  overflow-y: auto;
  background: var(--panel);
  border-right: 1px solid var(--line);
  transition: flex-basis 0.18s ease, width 0.18s ease;
}

.layout.is-collapsed .sidebar {
  flex-basis: var(--sidebar-collapsed-width);
  width: var(--sidebar-collapsed-width);
  padding: 16px 10px 12px;
}

.brand {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  padding: 0 4px 18px;
}

.layout.is-collapsed .brand {
  justify-content: center;
  padding: 0 0 18px;
}

.brand-mark {
  display: grid;
  flex: 0 0 30px;
  place-items: center;
  width: 30px;
  height: 30px;
  color: var(--on-primary);
  background: linear-gradient(135deg, var(--primary) 0%, var(--primary-deep) 100%);
  border-radius: 9px;
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-bold);
  box-shadow: 0 6px 14px -8px color-mix(in srgb, var(--primary-deep) 70%, transparent);
}

.brand-text {
  display: flex;
  flex-direction: column;
  line-height: 1.2;
  white-space: nowrap;
}

.brand-name {
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-bold);
  letter-spacing: 0.2px;
}

.brand-sub {
  margin-top: 2px;
  color: var(--muted);
  font-size: 10px;
  letter-spacing: 0.6px;
}

.nav {
  display: flex;
  flex-direction: column;
  gap: 1px;
}

.nav-group-label {
  padding: 14px 10px 6px;
  color: var(--muted);
  font-size: 10.5px;
  font-weight: var(--font-weight-semibold);
  letter-spacing: 0.6px;
}

.nav-group-divider {
  height: 1px;
  margin: 10px 8px;
  background: var(--line-2);
}

.nav-item {
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  height: 36px;
  padding: 0 10px;
  color: var(--text-2);
  font-size: var(--font-size-body);
  text-align: left;
  background: transparent;
  border: 0;
  border-radius: var(--radius-md);
  cursor: pointer;
  transition: background 0.15s ease, color 0.15s ease;
}

.layout.is-collapsed .nav-item {
  justify-content: center;
  padding: 0;
}

.nav-item:hover {
  color: var(--primary-deep);
  background: var(--nav-hover-bg);
}

.nav-item.active {
  position: relative;
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
}

.nav-item.active::before {
  position: absolute;
  top: 8px;
  bottom: 8px;
  left: 0;
  width: 2px;
  content: '';
  background: var(--gold);
  border-radius: 2px;
}

.nav-item.disabled,
.nav-item:disabled {
  color: var(--muted);
  cursor: not-allowed;
  background: transparent;
}

.nav-item.disabled::before,
.nav-item:disabled::before {
  display: none;
}

.nav-item.disabled:hover,
.nav-item:disabled:hover {
  color: var(--muted);
  background: transparent;
}

.nav-item.disabled .nav-icon,
.nav-item:disabled .nav-icon {
  color: var(--muted);
}

.nav-badge {
  padding: 1px 6px;
  color: var(--muted);
  font-size: 10px;
  white-space: nowrap;
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
}

.nav-caret {
  margin-left: auto;
  color: var(--muted);
  font-size: 11px;
}

.nav-sub {
  display: flex;
  flex-direction: column;
  gap: 1px;
  padding: 2px 0 6px 30px;
}

.nav-sub-item {
  display: block;
  width: 100%;
  height: 30px;
  padding: 0 10px;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  text-align: left;
  background: transparent;
  border: 0;
  border-radius: var(--radius-md);
  cursor: pointer;
  transition: background 0.15s ease, color 0.15s ease;
}

.nav-sub-item:hover {
  color: var(--primary-deep);
  background: var(--nav-hover-bg);
}

.nav-sub-item.active {
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
}

.nav-icon {
  color: var(--muted);
  font-size: 16px;
}

.nav-item:hover .nav-icon,
.nav-item.active .nav-icon {
  color: var(--primary-deep);
}

.nav-text {
  flex: 1;
  white-space: nowrap;
}

.side-foot {
  padding-top: var(--space-4);
  margin-top: auto;
  border-top: 1px solid var(--line-2);
}

.side-user {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  padding: 7px 8px;
  border-radius: var(--radius-md);
}

.layout.is-collapsed .side-user {
  justify-content: center;
  padding: 7px 0;
}

.nm {
  display: flex;
  flex-direction: column;
  line-height: 1.25;
  white-space: nowrap;
  overflow: hidden;
}

.nm b {
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.nm span {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.avatar {
  display: grid;
  place-items: center;
  flex: 0 0 28px;
  width: 28px;
  height: 28px;
  color: var(--primary-deep);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
  border-radius: 50%;
}

.avatar-sm {
  flex-basis: 26px;
  width: 26px;
  height: 26px;
}

.shell {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
  min-height: 100vh;
}

.topbar {
  position: sticky;
  top: 0;
  z-index: var(--z-topbar);
  display: flex;
  align-items: center;
  gap: 14px;
  height: var(--topbar-height);
  flex: 0 0 var(--topbar-height);
  padding: 0 24px;
  background: color-mix(in srgb, var(--panel) 92%, transparent);
  border-bottom: 1px solid var(--line);
  backdrop-filter: blur(6px);
}

.crumb {
  display: flex;
  align-items: center;
  gap: 7px;
  color: var(--muted);
  font-size: var(--font-size-sm);
  white-space: nowrap;
}

.crumb-root {
  color: var(--text-2);
}

.crumb b {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
}

.sep {
  color: var(--line);
}

.cmdbar {
  display: flex;
  align-items: center;
  width: 380px;
  max-width: 34vw;
  margin-left: 8px;
}

.cmd-trigger {
  display: flex;
  align-items: center;
  gap: 7px;
  width: 100%;
  height: 32px;
  padding: 0 10px;
  color: var(--muted);
  background: var(--input-alt-bg);
  border: 1px solid var(--line);
  border-radius: var(--radius-md);
  cursor: pointer;
  transition: border-color 0.15s ease, color 0.15s ease;
}

.cmd-trigger:hover {
  color: var(--primary-deep);
  border-color: var(--primary);
}

.cmd-placeholder {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  font-size: var(--font-size-sm);
  text-align: left;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.cmd-trigger kbd {
  padding: 0 var(--space-1);
  color: var(--muted);
  font-family: var(--mono);
  font-size: 10px;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: 5px;
}

/* 顶部路由进度条 */
.route-progress {
  position: fixed;
  top: 0;
  left: 0;
  z-index: 4000;
  width: 0;
  height: 2px;
  pointer-events: none;
  background: linear-gradient(90deg, var(--primary), var(--gold));
  opacity: 0;
}

.route-progress.loading {
  width: 78%;
  opacity: 1;
  transition: width 2.4s cubic-bezier(0.1, 0.7, 0.2, 1), opacity 0.1s ease;
}

.route-progress.done {
  width: 100%;
  opacity: 0;
  transition: width 0.18s ease, opacity 0.28s ease 0.1s;
}

/* 多页签栏 */
.tabs-bar {
  position: sticky;
  top: var(--topbar-height);
  z-index: calc(var(--z-topbar) - 1);
  display: flex;
  align-items: center;
  gap: var(--space-2);
  height: 38px;
  padding: 0 24px;
  background: var(--panel);
  border-bottom: 1px solid var(--line);
}

.tabs-scroll {
  display: flex;
  flex: 1;
  align-items: center;
  gap: 6px;
  min-width: 0;
  height: 100%;
  overflow-x: auto;
  scrollbar-width: none;
}

.tabs-scroll::-webkit-scrollbar {
  display: none;
}

.tab-chip {
  position: relative;
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  gap: 6px;
  height: 27px;
  padding: 0 10px;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  white-space: nowrap;
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-btn);
  cursor: pointer;
  transition: color 0.15s ease, background 0.15s ease, border-color 0.15s ease;
}

.tab-chip:hover {
  color: var(--primary-deep);
  border-color: var(--primary-soft);
}

.tab-chip.active {
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
  border-color: var(--primary-soft);
}

.tab-chip.active::after {
  position: absolute;
  right: 8px;
  bottom: -1px;
  left: 8px;
  height: 2px;
  content: '';
  background: var(--gold);
  border-radius: 2px;
}

.tab-close {
  margin-right: -3px;
  color: var(--muted);
  font-size: 10px;
  border-radius: 50%;
  transition: color 0.15s ease, background 0.15s ease;
}

.tab-close:hover {
  color: var(--red);
  background: var(--red-soft);
}

.tabs-tools {
  display: flex;
  flex: 0 0 auto;
  align-items: center;
  gap: 2px;
  padding-left: var(--space-2);
  border-left: 1px solid var(--line-2);
}

.tab-tool {
  display: grid;
  place-items: center;
  width: 26px;
  height: 26px;
  color: var(--muted);
  background: transparent;
  border: 0;
  border-radius: var(--radius-md);
  cursor: pointer;
  transition: color 0.15s ease, background 0.15s ease;
}

.tab-tool:hover {
  color: var(--primary-deep);
  background: var(--nav-hover-bg);
}

/* 页签右键菜单 */
.tab-menu {
  position: fixed;
  z-index: 3100;
  display: flex;
  flex-direction: column;
  min-width: 140px;
  padding: 6px;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-md);
  box-shadow: var(--shadow-card);
}

.tab-menu-item {
  height: 32px;
  padding: 0 10px;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  text-align: left;
  background: transparent;
  border: 0;
  border-radius: var(--radius-sm, 10px);
  cursor: pointer;
}

.tab-menu-item:hover {
  color: var(--primary-deep);
  background: var(--primary-soft);
}

/* 页面切换过渡 */
.page-fade-enter-active,
.page-fade-leave-active {
  transition: opacity 0.12s ease, transform 0.12s ease;
}

.page-fade-enter-from {
  opacity: 0;
  transform: translateY(4px);
}

.page-fade-leave-to {
  opacity: 0;
}

.top-actions {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  margin-left: auto;
}

.icon-btn {
  display: grid;
  place-items: center;
  width: 30px;
  height: 30px;
  color: var(--text-2);
  background: transparent;
  border: 1px solid transparent;
  border-radius: var(--radius-md);
  cursor: pointer;
  transition: background 0.15s ease, color 0.15s ease;
}

.icon-btn:hover {
  color: var(--primary-deep);
  background: var(--nav-hover-bg);
}

.collapse-btn {
  border-color: var(--line);
}

.top-user {
  display: flex;
  flex-direction: column;
  line-height: 1.3;
}

.top-user b {
  color: var(--text);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}

.top-user span {
  color: var(--muted);
  font-size: 10px;
}

.logout-icon {
  margin-right: var(--space-1);
}

.view {
  flex: 1;
  padding: 22px 24px 36px;
}

.statusbar {
  display: flex;
  align-items: center;
  gap: 10px;
  height: var(--statusbar-height);
  flex: 0 0 var(--statusbar-height);
  padding: 0 24px;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  background: transparent;
  border-top: 1px solid var(--line-2);
}

.dot-live {
  display: inline-block;
  width: 6px;
  height: 6px;
  background: var(--dot-live);
  border-radius: 50%;
}

.spacer {
  flex: 1;
}

@media (max-width: 1100px) {
  .cmdbar {
    display: none;
  }

  .top-user {
    display: none;
  }
}

/* ===================== 移动端（< 900px）：抽屉侧栏 + 底部功能菜单 =====================
   断点与 tokens.css 的 --bp-md、composables/useIsMobile.ts 的 MOBILE_BREAKPOINT 一致 */

.mobile-menu-btn,
.mobile-title,
.mobile-avatar,
.drawer-close,
.drawer-logout,
.mobile-tabbar,
.mobile-more {
  display: none;
}

.nav-mask {
  position: fixed;
  inset: 0;
  z-index: 30;
  background: color-mix(in srgb, var(--scrim) 44%, transparent);
  opacity: 0;
  pointer-events: none;
  transition: opacity 0.2s ease;
}

.nav-mask.show {
  opacity: 1;
  pointer-events: auto;
}

@media (min-width: 901px) {
  .nav-mask {
    display: none;
  }
}

@media (max-width: 900px) {
  .sidebar {
    position: fixed;
    top: 0;
    bottom: 0;
    left: 0;
    z-index: 40;
    flex-basis: auto;
    width: 278px;
    height: 100vh;
    padding: 12px 10px;
    box-shadow: 24px 0 60px -40px color-mix(in srgb, var(--scrim) 55%, transparent);
    transform: translateX(-102%);
    transition: transform 0.24s cubic-bezier(0.22, 0.8, 0.3, 1);
  }

  .layout.mobile-nav-open .sidebar {
    transform: translateX(0);
  }

  .brand {
    padding: 0 2px 12px;
    padding-right: 46px;
  }

  .drawer-close {
    position: absolute;
    top: 10px;
    right: 8px;
    display: grid;
    width: var(--touch-target);
    height: var(--touch-target);
  }

  .nav-item {
    height: var(--touch-target);
  }

  .nav-sub {
    padding: 2px 0 4px 28px;
  }

  .nav-sub-item {
    height: 38px;
    font-size: 12.5px;
  }

  .side-foot {
    padding-top: var(--space-3);
  }

  .drawer-logout {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    width: 100%;
    height: var(--touch-target);
    margin-top: 4px;
    color: var(--text-2);
    font-size: var(--font-size-sm);
    background: transparent;
    border: 0;
    border-radius: var(--radius-md);
    cursor: pointer;
  }

  .drawer-logout:hover {
    color: var(--primary-deep);
    background: var(--nav-hover-bg);
  }

  .topbar {
    height: var(--mobile-topbar-height);
    flex-basis: var(--mobile-topbar-height);
    gap: 4px;
    padding: 0 8px;
  }

  .mobile-menu-btn {
    display: grid;
    width: var(--touch-target);
    height: var(--touch-target);
  }

  .collapse-btn,
  .crumb,
  .cmdbar,
  .top-actions {
    display: none;
  }

  .mobile-title {
    display: block;
    flex: 1;
    min-width: 0;
    overflow: hidden;
    color: var(--text);
    font-size: 14px;
    font-weight: var(--font-weight-strong);
    letter-spacing: 0.1px;
    text-align: center;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .mobile-avatar {
    display: grid;
    margin: 0 8px 0 0;
  }

  .tabs-bar {
    display: none;
  }

  .view {
    padding: var(--space-6) var(--space-6) calc(var(--mobile-tabbar-height) + 18px + env(safe-area-inset-bottom, 0px));
  }

  .statusbar {
    display: none;
  }

  .mobile-tabbar {
    position: fixed;
    right: 0;
    bottom: 0;
    left: 0;
    z-index: 25;
    display: flex;
    height: calc(var(--mobile-tabbar-height) + env(safe-area-inset-bottom, 0px));
    padding-bottom: env(safe-area-inset-bottom, 0px);
    background: color-mix(in srgb, var(--panel) 98%, transparent);
    border-top: 1px solid var(--line);
  }

  .m-tab {
    position: relative;
    display: flex;
    flex: 1;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 2px;
    min-width: 0;
    color: var(--muted);
    font-size: 10px;
    line-height: 1.1;
    white-space: nowrap;
    background: transparent;
    border: 0;
    cursor: pointer;
  }

  .m-tab.active {
    color: var(--primary-deep);
    font-weight: var(--font-weight-strong);
  }

  .m-tab.active::before {
    position: absolute;
    top: 0;
    left: 50%;
    width: 22px;
    height: 2px;
    content: '';
    background: var(--gold);
    border-radius: 2px;
    transform: translateX(-50%);
  }

  .m-tab-icon {
    font-size: 18px;
  }

  .m-tab-text {
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .mobile-more {
    position: fixed;
    right: 0;
    bottom: calc(var(--mobile-tabbar-height) + env(safe-area-inset-bottom, 0px));
    left: 0;
    z-index: 50;
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 10px 16px 16px;
    pointer-events: none;
    visibility: hidden;
    background: var(--panel);
    border-radius: 18px 18px 0 0;
    box-shadow: 0 -24px 60px -30px color-mix(in srgb, var(--scrim) 45%, transparent);
    transform: translateY(calc(100% + var(--mobile-tabbar-height) + 24px));
    transition: transform 0.26s cubic-bezier(0.22, 0.8, 0.3, 1), visibility 0.26s;
  }

  .mobile-more.show {
    pointer-events: auto;
    visibility: visible;
    transform: translateY(0);
  }

  .mobile-more-head {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  .mobile-more-head b {
    font-size: var(--font-size-lg);
    font-weight: var(--font-weight-strong);
  }

  .mobile-more-head .icon-btn {
    width: 40px;
    height: 40px;
    margin-left: auto;
  }

  .mobile-more-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 4px 10px;
  }

  .more-item {
    display: flex;
    align-items: center;
    gap: 10px;
    height: 48px;
    padding: 0 10px;
    color: var(--text-2);
    font-size: 12.5px;
    text-align: left;
    background: transparent;
    border: 0;
    border-radius: var(--radius-sm);
    cursor: pointer;
  }

  .more-item:hover,
  .more-item:active {
    color: var(--primary-deep);
    background: var(--primary-soft);
  }

  .more-ico {
    display: grid;
    flex: 0 0 30px;
    place-items: center;
    width: 30px;
    height: 30px;
    color: var(--muted);
    background: var(--panel-2);
    border-radius: var(--radius-md);
  }

  .more-item:hover .more-ico {
    color: var(--primary-deep);
    background: var(--panel);
  }

  .more-ico .el-icon {
    font-size: 16px;
  }

  .more-text {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}
</style>
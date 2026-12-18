<template>
  <div class="page-container">
    <BreadcrumbNav :items="[{ name: '首页', path: '/' }, { name: '搜索' }]" />
    <header class="page-head">
      <p class="kicker">STAR LIBRARY · SEARCH</p>
      <h1 class="page-head__title">站内搜索</h1>
      <p class="page-head__sub">搜索公开素材（本页不进入搜索引擎索引）</p>
    </header>

    <form class="search-form panel" role="search" @submit.prevent="onSubmit">
      <input
        v-model="keywordInput"
        class="search-input"
        type="search"
        name="keyword"
        maxlength="50"
        placeholder="输入关键词，如：模板、剪辑、效率"
        aria-label="搜索关键词"
      />
      <button type="submit" class="btn btn--primary">搜索</button>
    </form>

    <p v-if="keyword !== ''" class="search-result-meta">
      关键词「{{ keyword }}」共 {{ resultData.page.total }} 条结果
    </p>

    <div v-if="resultData.failed" class="panel empty-panel">
      <p class="empty-text">搜索失败或关键词不合法，请调整关键词后重试。</p>
    </div>
    <div v-else-if="keyword !== '' && resultData.page.list.length === 0" class="panel empty-panel">
      <p class="empty-text">没有找到匹配的素材。</p>
    </div>
    <div v-else-if="resultData.page.list.length > 0" class="card-grid card-grid--3">
      <ResourceCard
        v-for="(item, index) in resultData.page.list"
        :key="item.resource_id"
        :item="item"
        :index="(resultData.page.page - 1) * resultData.page.page_size + index"
      />
    </div>
    <div v-else class="panel empty-panel">
      <p class="empty-text">请输入关键词开始搜索。</p>
    </div>

    <PagerNav
      v-if="keyword !== '' && !resultData.failed"
      :page="resultData.page.page"
      :page-size="resultData.page.page_size"
      :total="resultData.page.total"
      base-path="/search"
      :extra-query="{ keyword }"
    />
  </div>
</template>

<script setup lang="ts">
import type { PageData, ResourceListItem } from '~/shared/types'
import { emptyPage } from '~/shared/format'
import { searchResources } from '~/lib/api'

interface SearchResult {
  page: PageData<ResourceListItem>
  failed: boolean
}

const PAGE_SIZE = 20

const route = useRoute()
const site = useSiteConfig()
const apiBase = useApiBase()

const keyword = computed<string>(() => {
  const raw = route.query.keyword
  return typeof raw === 'string' ? raw.trim() : ''
})

const page = computed<number>(() => {
  const raw = Number(route.query.page)
  return Number.isFinite(raw) && raw >= 1 ? Math.floor(raw) : 1
})

const keywordInput = ref<string>(keyword.value)

function onSubmit(): void {
  const next = keywordInput.value.trim()
  navigateTo({ path: '/search', query: next !== '' ? { keyword: next } : {} })
}

const { data } = await useAsyncData<SearchResult>('search-results', async () => {
  if (keyword.value === '') {
    return { page: emptyPage<ResourceListItem>(1, PAGE_SIZE), failed: false }
  }
  try {
    const result = await searchResources(apiBase, {
      keyword: keyword.value,
      page: page.value,
      page_size: PAGE_SIZE,
      sort: 'created_at:desc'
    })
    return { page: result, failed: false }
  } catch {
    return { page: emptyPage<ResourceListItem>(page.value, PAGE_SIZE), failed: true }
  }
}, { watch: [keyword, page] })

const resultData = computed<SearchResult>(() => data.value || {
  page: emptyPage<ResourceListItem>(page.value, PAGE_SIZE),
  failed: false
})

usePageSeo({
  title: `搜索 - ${site.siteName}`,
  description: `搜索${site.siteName}公开素材。`,
  canonicalPath: '/search',
  noindex: true
})
</script>

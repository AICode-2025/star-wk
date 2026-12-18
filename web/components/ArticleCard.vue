<template>
  <NuxtLink :to="path || fallbackPath" class="v3-card v3-card--article">
    <div class="v3-card__head">
      <div class="v3-avatar" :class="isWeekly ? 'v3-avatar--weekly' : 'v3-avatar--article'">
        <span class="v3-avatar__icon">{{ isWeekly ? '周' : '资' }}</span>
      </div>
      <div class="v3-card__head-main">
        <span class="v3-cat">{{ typeLabel }}</span>
        <span v-if="issueNo !== ''" class="v3-sub">{{ issueNo }}</span>
      </div>
      <div class="v3-card__badges">
        <span v-for="tag in tagList" :key="tag" class="v3-tag">{{ tag }}</span>
      </div>
    </div>
    <div class="v3-meta">
      <span class="v3-meta__idx">{{ indexText }}</span>
      <span v-if="dateText !== ''" class="v3-meta__date">{{ dateText }}</span>
      <span v-if="periodText !== ''" class="v3-meta__date">{{ periodText }}</span>
    </div>
    <h3 class="v3-title">{{ item.title }}</h3>
    <p v-if="summaryText !== ''" class="v3-summary">{{ summaryText }}</p>
    <div v-if="coverSrc !== ''" class="v3-cover-wrap">
      <img :src="coverSrc" :alt="item.title" class="v3-cover" loading="lazy" />
    </div>
    <div class="v3-foot">
      <span class="v3-foot__txt">{{ isWeekly ? '查看周报' : '阅读全文' }}</span>
      <span class="v3-foot__arrow">→</span>
    </div>
  </NuxtLink>
</template>

<script setup lang="ts">
import type { ArticleListItem, ContentType } from '~/shared/types'
import { resolveContentPath } from '~/shared/seo-core'
import { formatDateOnly, formatPeriodText, oneLine, visibleTags } from '~/shared/format'
import { resolveApiUrl } from '~/lib/api'

const props = withDefaults(defineProps<{
  item: ArticleListItem
  index?: number
  contentType?: ContentType
}>(), { index: 0, contentType: undefined })

const apiBase = useApiBase()

const isWeekly = computed<boolean>(() => props.item.type === 'weekly' || props.item.content_type === 'weekly')
const contentType = computed<ContentType>(() => props.contentType || (isWeekly.value ? 'weekly' : 'article'))
const fallbackPath = computed<string>(() => (isWeekly.value ? '/weeklies' : '/articles'))
const path = computed<string>(() => resolveContentPath(contentType.value, props.item.slug, props.item.seo?.canonical_path))
const typeLabel = computed<string>(() => (isWeekly.value ? '周报' : '资讯'))
const issueNo = computed<string>(() => (isWeekly.value && props.item.issue_no ? String(props.item.issue_no) : ''))
const indexText = computed<string>(() => {
  const n = (props.index || 0) + 1
  return 'NO.' + (n < 10 ? '0' + String(n) : String(n))
})
const dateText = computed<string>(() => formatDateOnly(props.item.published_at))
const periodText = computed<string>(() => {
  if (!isWeekly.value) return ''
  return formatPeriodText(props.item.period_start, props.item.period_end)
})
const tagList = computed<string[]>(() => visibleTags(props.item.tags, 2))
const summaryText = computed<string>(() => oneLine(props.item.summary || ''))
const coverSrc = computed<string>(() => {
  const raw = String(props.item.cover_url || '').trim()
  if (raw === '') return ''
  return resolveApiUrl(apiBase, raw)
})
</script>

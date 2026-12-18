<template>
  <NuxtLink :to="path || '/resources'" class="v3-card">
    <div class="v3-card__head">
      <div class="v3-avatar" :class="avatarClass">
        <span class="v3-avatar__icon">{{ iconText }}</span>
      </div>
      <div class="v3-card__head-main">
        <span class="v3-cat">{{ typeLabel }}</span>
        <span v-if="subLabel !== ''" class="v3-sub">{{ subLabel }}</span>
      </div>
      <div class="v3-card__badges">
        <span class="v3-tag" :class="tierClass">{{ tierLabel }}</span>
        <span v-if="formatText !== ''" class="v3-tag v3-tag--gray">{{ formatText }}</span>
      </div>
    </div>
    <div class="v3-meta">
      <span class="v3-meta__idx">{{ indexText }}</span>
      <span v-if="dateText !== ''" class="v3-meta__date">{{ dateText }}</span>
    </div>
    <h3 class="v3-title">{{ item.title }}</h3>
    <p v-if="summaryText !== ''" class="v3-summary">{{ summaryText }}</p>
    <div v-if="coverSrc !== ''" class="v3-cover-wrap">
      <img :src="coverSrc" :alt="item.title" class="v3-cover" loading="lazy" />
    </div>
    <div class="v3-foot">
      <span class="v3-foot__txt">{{ storageKindLabel(item.storage_kind) }} · 查看详情</span>
      <span class="v3-foot__arrow">→</span>
    </div>
  </NuxtLink>
</template>

<script setup lang="ts">
import type { ResourceListItem } from '~/shared/types'
import { resolveContentPath } from '~/shared/seo-core'
import {
  formatDateOnly,
  oneLine,
  resourceTypeLabel,
  storageKindLabel,
  subtypeLabel,
  tierKey,
  tierText
} from '~/shared/format'
import { resolveApiUrl } from '~/lib/api'

const props = withDefaults(defineProps<{
  item: ResourceListItem
  index?: number
}>(), { index: 0 })

const apiBase = useApiBase()

const path = computed<string>(() => resolveContentPath('resource', props.item.slug, props.item.seo?.canonical_path))
const typeLabel = computed<string>(() => resourceTypeLabel(props.item.type))
const subLabel = computed<string>(() => subtypeLabel(props.item.subtype))
const tierLabel = computed<string>(() => tierText(props.item))
const tierClass = computed<string>(() => `v3-tag--${tierKey(props.item)}`)
const formatText = computed<string>(() => (props.item.format ? String(props.item.format).toUpperCase() : ''))
const indexText = computed<string>(() => {
  const n = (props.index || 0) + 1
  return 'NO.' + (n < 10 ? '0' + String(n) : String(n))
})
const dateText = computed<string>(() => formatDateOnly(props.item.updated_at || props.item.created_at))
const summaryText = computed<string>(() => oneLine(props.item.summary || props.item.subtitle || ''))
const coverSrc = computed<string>(() => {
  const raw = String(props.item.cover_url || '').trim()
  if (raw === '') return ''
  return resolveApiUrl(apiBase, raw)
})
const avatarClass = computed<string>(() => {
  const type = props.item.type
  if (type === 'software' || type === 'archive' || type === 'template' || type === 'dataset') return 'v3-avatar--code'
  if (type === 'video' || type === 'course' || type === 'audio' || type === 'image') return 'v3-avatar--media'
  if (type === 'link' || type === 'pan') return 'v3-avatar--link'
  return 'v3-avatar--doc'
})
const ICON_TEXT: Record<string, string> = {
  document: 'DOC',
  template: 'TPL',
  archive: 'ZIP',
  software: 'APP',
  dataset: 'DATA',
  link: 'URL',
  pan: 'PAN',
  book: 'BOOK',
  course: 'CRS',
  video: 'VID',
  audio: 'AUD',
  image: 'IMG'
}
const iconText = computed<string>(() => ICON_TEXT[props.item.type] || 'FILE')
</script>

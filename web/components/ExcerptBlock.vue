<template>
  <section v-if="hasAny" id="excerpt" class="panel excerpt-block">
    <template v-if="summaryText !== ''">
      <h2 id="summary" class="section-title">摘要</h2>
      <p class="detail-summary">{{ summaryText }}</p>
    </template>

    <template v-if="pointList.length > 0">
      <h2 id="points" class="section-title" :class="{ 'excerpt-block__sub': summaryText !== '' }">要点</h2>
      <ul class="key-points">
        <li v-for="(point, index) in pointList" :key="index">{{ point }}</li>
      </ul>
    </template>

    <dl v-if="updatedText !== '' || sourceText !== '' || sourceHref !== ''" class="meta-table meta-table--compact excerpt-meta">
      <div v-if="updatedText !== ''" class="meta-row">
        <dt>更新时间</dt>
        <dd>{{ updatedText }}</dd>
      </div>
      <div v-if="sourceText !== '' || sourceHref !== ''" class="meta-row">
        <dt>来源</dt>
        <dd>
          <a
            v-if="sourceHref !== ''"
            :href="sourceHref"
            class="text-link"
            :target="sourceHref.startsWith('http') ? '_blank' : undefined"
            :rel="sourceHref.startsWith('http') ? 'noopener noreferrer' : undefined"
          >{{ sourceText || '查看来源' }}</a>
          <template v-else>{{ sourceText }}</template>
        </dd>
      </div>
    </dl>
  </section>
</template>

<script setup lang="ts">
import { formatDateOnly, oneLine } from '~/shared/format'

const props = withDefaults(defineProps<{
  summary?: string | null
  keyPoints?: string[] | null
  updatedAt?: string | null
  sourceName?: string | null
  sourceUrl?: string | null
}>(), {
  summary: '',
  keyPoints: () => [],
  updatedAt: '',
  sourceName: '',
  sourceUrl: ''
})

const summaryText = computed<string>(() => oneLine(props.summary))
const pointList = computed<string[]>(() => {
  if (!Array.isArray(props.keyPoints)) return []
  return props.keyPoints.map((p) => oneLine(p)).filter((p) => p !== '').slice(0, 5)
})
const updatedText = computed<string>(() => formatDateOnly(props.updatedAt))
const sourceText = computed<string>(() => oneLine(props.sourceName))
const sourceHref = computed<string>(() => {
  const raw = oneLine(props.sourceUrl)
  if (/^https?:\/\//i.test(raw)) return raw
  if (raw.startsWith('/')) return raw
  return ''
})
const hasAny = computed<boolean>(() => (
  summaryText.value !== '' ||
  pointList.value.length > 0 ||
  updatedText.value !== '' ||
  sourceText.value !== '' ||
  sourceHref.value !== ''
))
</script>

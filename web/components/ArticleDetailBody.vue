<template>
  <div class="detail-layout">
    <div class="detail-main">
      <header class="panel detail-head">
        <div class="detail-badges">
          <span class="v3-tag v3-tag--gold">{{ typeLabel }}</span>
          <span v-if="issueNo !== ''" class="v3-tag v3-tag--gray">{{ issueNo }}</span>
          <span v-for="tag in tagList" :key="tag" class="v3-tag">{{ tag }}</span>
        </div>
        <h1 class="detail-title">{{ article.title }}</h1>
        <div class="detail-meta-row">
          <span v-if="dateText !== ''">发布 {{ dateText }}</span>
          <span v-if="periodText !== ''">周期 {{ periodText }}</span>
          <span v-if="authorDisplay !== ''">作者 {{ authorDisplay }}</span>
        </div>
      </header>

      <div v-if="coverSrc !== ''" class="panel detail-cover-panel">
        <img :src="coverSrc" :alt="article.title" class="detail-cover" />
      </div>

      <ExcerptBlock
        :summary="seo.summary"
        :key-points="seo.keyPoints"
        :updated-at="excerptUpdatedAt"
        :source-name="seo.sourceName"
        :source-url="seo.sourceUrl"
      />

      <section id="content" class="panel">
        <h2 class="section-title">正文</h2>
        <div v-if="contentHtml !== ''" class="prose" v-html="contentHtml"></div>
        <p v-else class="empty-text">暂无正文内容。</p>
      </section>

      <section v-if="seo.relatedLinks.length > 0" id="related" class="panel">
        <h2 class="section-title">相关内容</h2>
        <ul class="related-list">
          <li v-for="link in seo.relatedLinks" :key="link.content_type + link.slug" class="related-item">
            <NuxtLink :to="contentPath(link.content_type, link.slug)" class="related-link">
              {{ link.title }}
            </NuxtLink>
            <span class="related-type">{{ contentTypeLabel(link.content_type) }}</span>
          </li>
        </ul>
      </section>
    </div>

    <aside class="detail-side">
      <section class="panel side-card">
        <p class="kicker">{{ kicker }}</p>
        <h2 class="side-title">文章信息</h2>
        <dl class="meta-table meta-table--compact">
          <div v-if="issueNo !== ''" class="meta-row">
            <dt>期号</dt>
            <dd>{{ issueNo }}</dd>
          </div>
          <div v-if="periodText !== ''" class="meta-row">
            <dt>覆盖周期</dt>
            <dd>{{ periodText }}</dd>
          </div>
          <div v-if="dateText !== ''" class="meta-row">
            <dt>发布时间</dt>
            <dd>{{ dateText }}</dd>
          </div>
          <div v-if="updatedText !== ''" class="meta-row">
            <dt>更新时间</dt>
            <dd>{{ updatedText }}</dd>
          </div>
          <div class="meta-row">
            <dt>作者</dt>
            <dd>{{ authorDisplay }}</dd>
          </div>
          <div v-if="seo.sourceName !== ''" class="meta-row">
            <dt>来源</dt>
            <dd>{{ seo.sourceName }}</dd>
          </div>
          <div v-if="sourceUrlSafe !== ''" class="meta-row">
            <dt>来源链接</dt>
            <dd>
              <a
                :href="sourceUrlSafe"
                class="text-link"
                :target="sourceUrlSafe.startsWith('http') ? '_blank' : undefined"
                :rel="sourceUrlSafe.startsWith('http') ? 'noopener noreferrer' : undefined"
              >查看来源</a>
            </dd>
          </div>
        </dl>
      </section>

      <section class="panel side-card">
        <h2 class="side-title">目录</h2>
        <ul class="toc">
          <li v-if="seo.summary !== ''" class="toc__item"><a href="#summary" class="toc__link">摘要</a></li>
          <li v-if="seo.keyPoints.length > 0" class="toc__item"><a href="#points" class="toc__link">要点</a></li>
          <li class="toc__item"><a href="#content" class="toc__link">正文</a></li>
          <li v-if="seo.relatedLinks.length > 0" class="toc__item"><a href="#related" class="toc__link">相关内容</a></li>
        </ul>
      </section>
    </aside>
  </div>
</template>

<script setup lang="ts">
import type { ArticleDetail, ContentType } from '~/shared/types'
import type { ResolvedSeo } from '~/shared/seo-core'
import { contentPath } from '~/shared/seo-core'
import { formatDateOnly, formatPeriodText, visibleTags } from '~/shared/format'
import { resolveApiUrl } from '~/lib/api'

const props = defineProps<{
  article: ArticleDetail
  seo: ResolvedSeo
  contentType: ContentType
}>()

const site = useSiteConfig()
const apiBase = useApiBase()

const isWeekly = computed<boolean>(() => props.contentType === 'weekly')
const typeLabel = computed<string>(() => (isWeekly.value ? '周报' : '资讯'))
const kicker = computed<string>(() => (isWeekly.value ? 'WEEKLY · 周报' : 'INFO · 资讯'))
const issueNo = computed<string>(() => (isWeekly.value && props.article.issue_no ? String(props.article.issue_no) : ''))
const dateText = computed<string>(() => formatDateOnly(props.article.published_at))
const periodText = computed<string>(() => (isWeekly.value ? formatPeriodText(props.article.period_start, props.article.period_end) : ''))
const updatedText = computed<string>(() => formatDateOnly(props.seo.contentUpdatedAt))
const excerptUpdatedAt = computed<string>(() => {
  const seo = props.article.seo
  if (!seo || typeof seo !== 'object') return ''
  return seo.content_updated_at ? String(seo.content_updated_at) : ''
})
const authorDisplay = computed<string>(() => props.seo.authorName || site.siteName)
const tagList = computed<string[]>(() => visibleTags(props.article.tags, 4))
const contentHtml = computed<string>(() => (props.article.content_html ? String(props.article.content_html) : ''))
const coverSrc = computed<string>(() => {
  const raw = String(props.article.cover_url || '').trim()
  if (raw === '') return ''
  return resolveApiUrl(apiBase, raw)
})
const sourceUrlSafe = computed<string>(() => {
  const raw = props.seo.sourceUrl
  if (/^https?:\/\//i.test(raw)) return raw
  if (raw.startsWith('/')) return raw
  return ''
})

function contentTypeLabel(type: ContentType): string {
  if (type === 'resource') return '素材'
  if (type === 'weekly') return '周报'
  return '资讯'
}
</script>

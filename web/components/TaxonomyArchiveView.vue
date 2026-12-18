<template>
  <div class="page-container">
    <BreadcrumbNav :items="breadcrumbs" />
    <header class="page-head">
      <p class="kicker">{{ kicker }}</p>
      <h1 class="page-head__title">{{ archive.taxonomy.name }}</h1>
      <p class="page-head__sub">{{ summaryText }}</p>
    </header>

    <section v-if="archive.resources.length > 0" class="home-section">
      <div class="section-head">
        <div>
          <p class="kicker">RESOURCES</p>
          <h2 class="section-head__title">相关素材</h2>
        </div>
        <NuxtLink to="/resources" class="section-head__more">查看全部素材 →</NuxtLink>
      </div>
      <div class="card-grid card-grid--3">
        <ResourceCard
          v-for="(item, index) in archive.resources"
          :key="item.resource_id"
          :item="item"
          :index="(archive.page - 1) * archive.pageSize + index"
        />
      </div>
    </section>

    <section v-if="archive.articles.length > 0" class="home-section">
      <div class="section-head">
        <div>
          <p class="kicker">ARTICLES</p>
          <h2 class="section-head__title">相关资讯</h2>
        </div>
        <NuxtLink to="/articles" class="section-head__more">查看全部资讯 →</NuxtLink>
      </div>
      <div class="card-grid card-grid--2">
        <ArticleCard
          v-for="(item, index) in archive.articles"
          :key="item.article_id"
          :item="item"
          :index="(archive.page - 1) * archive.pageSize + index"
          content-type="article"
        />
      </div>
    </section>

    <div v-if="archive.resources.length === 0 && archive.articles.length === 0" class="panel empty-panel">
      <p class="empty-text">该{{ archive.kindLabel }}下暂无公开内容。</p>
    </div>

    <PagerNav
      v-if="archive.totalPages > 1"
      :page="archive.page"
      :page-size="archive.pageSize"
      :total="archive.resourceTotal + archive.articleTotal"
      :total-pages="archive.totalPages"
      :base-path="archive.basePath"
      path-mode="path"
    />
  </div>
</template>

<script setup lang="ts">
import type { TaxonomyArchiveData } from '~/composables/useTaxonomyArchive'

const props = defineProps<{
  archive: TaxonomyArchiveData
}>()

const kicker = computed<string>(() => (props.archive.kind === 'category' ? 'STAR LIBRARY · CATEGORY' : 'STAR LIBRARY · TAG'))
const breadcrumbs = computed(() => [
  { name: '首页', path: '/' },
  { name: props.archive.kindLabel, path: props.archive.kind === 'category' ? '/categories' : '/tags' },
  { name: props.archive.taxonomy.name }
])
const summaryText = computed<string>(() => {
  const parts = [`共 ${props.archive.resourceTotal} 份公开素材`]
  if (props.archive.kind === 'tag') parts.push(`${props.archive.articleTotal} 篇公开资讯`)
  if (props.archive.page > 1) parts.push(`第 ${props.archive.page} 页`)
  return parts.join(' · ')
})
</script>

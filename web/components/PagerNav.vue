<template>
  <nav v-if="totalPages > 1" class="pager" aria-label="分页">
    <NuxtLink
      v-if="page > 1"
      :to="pageLink(page - 1)"
      class="pager__btn"
    >
      上一页
    </NuxtLink>
    <span v-else class="pager__btn pager__btn--disabled">上一页</span>
    <span class="pager__info">第 {{ page }} / {{ totalPages }} 页 · 共 {{ total }} 条</span>
    <NuxtLink
      v-if="page < totalPages"
      :to="pageLink(page + 1)"
      class="pager__btn"
    >
      下一页
    </NuxtLink>
    <span v-else class="pager__btn pager__btn--disabled">下一页</span>
  </nav>
</template>

<script setup lang="ts">
const props = withDefaults(defineProps<{
  page: number
  pageSize: number
  total: number
  basePath: string
  extraQuery?: Record<string, string>
  totalPages?: number
  pathMode?: 'query' | 'path'
}>(), { extraQuery: () => ({}), totalPages: undefined, pathMode: 'query' })

const totalPages = computed<number>(() => {
  if (typeof props.totalPages === 'number' && props.totalPages >= 1) return Math.floor(props.totalPages)
  const size = Math.max(1, Number(props.pageSize) || 20)
  return Math.max(1, Math.ceil((Number(props.total) || 0) / size))
})

function pageLink(target: number): { path: string; query: Record<string, string> } {
  if (props.pathMode === 'path') {
    const base = props.basePath.replace(/\/+$/, '')
    return { path: target > 1 ? `${base}/page/${target}` : base, query: {} }
  }
  const query: Record<string, string> = { ...props.extraQuery }
  if (target > 1) query.page = String(target)
  return { path: props.basePath, query }
}
</script>

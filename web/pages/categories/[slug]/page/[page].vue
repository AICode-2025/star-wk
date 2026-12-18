<template>
  <TaxonomyArchiveView :archive="archive" />
</template>

<script setup lang="ts">
import { useTaxonomyArchive, useTaxonomyPageSeo } from '~/composables/useTaxonomyArchive'

const route = useRoute()
const slug = String(route.params.slug || '')
const rawPage = Number(route.params.page)
if (!Number.isFinite(rawPage) || rawPage < 2 || Math.floor(rawPage) !== rawPage) {
  throw createError({ statusCode: 404, statusMessage: '页码不存在', fatal: true })
}
const archive = await useTaxonomyArchive('category', slug, rawPage)
useTaxonomyPageSeo(archive)
</script>

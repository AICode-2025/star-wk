<template>
  <TaxonomyArchiveView :archive="archive" />
</template>

<script setup lang="ts">
import { useTaxonomyArchive, useTaxonomyPageSeo } from '~/composables/useTaxonomyArchive'

const route = useRoute()
const slug = String(route.params.slug || '')
const archive = await useTaxonomyArchive('category', slug, 1)
useTaxonomyPageSeo(archive)
</script>

<template>
  <nav class="breadcrumb" aria-label="面包屑">
    <ol class="breadcrumb__list">
      <li v-for="(item, index) in items" :key="item.name + index" class="breadcrumb__item">
        <NuxtLink v-if="item.path && index < items.length - 1" :to="item.path" class="breadcrumb__link">
          {{ item.name }}
        </NuxtLink>
        <span v-else class="breadcrumb__current">{{ item.name }}</span>
        <span v-if="index < items.length - 1" class="breadcrumb__sep">/</span>
      </li>
    </ol>
  </nav>
</template>

<script setup lang="ts">
import type { BreadcrumbItem } from '~/shared/seo-core'

defineProps<{
  items: BreadcrumbItem[]
}>()
</script>

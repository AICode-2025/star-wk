<template>
  <NuxtLayout>
    <NuxtPage :key="$route.path" />
  </NuxtLayout>
</template>

<script setup lang="ts">
useOrganizationJsonLd()
</script>

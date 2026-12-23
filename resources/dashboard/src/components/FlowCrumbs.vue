<script setup lang="ts">
import CrumbSlash from './CrumbSlash.vue'
import { wrapClass } from '../style'

/**
 * The breadcrumb of a flow's page: Flows, the flow, maybe its section; `current` is the current crumb, `wrap` lets a
 * long one break; a slot holds what it cannot.
 */
defineProps<{
  slug: string
  name: string
  section?: { route: 'cases' | 'conversations'; text: string }
  current?: string
  wrap?: boolean
}>()
</script>

<template>
  <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
    <RouterLink to="/flows" class="text-muted no-underline">Flows</RouterLink>
    <CrumbSlash />
    <RouterLink :to="{ name: 'versions', params: { slug } }" class="text-muted no-underline" :class="wrapClass">{{ name }}</RouterLink>
    <CrumbSlash />
    <template v-if="section !== undefined">
      <RouterLink :to="{ name: section.route, params: { slug } }" class="text-muted no-underline">{{ section.text }}</RouterLink>
      <CrumbSlash />
    </template>
    <span v-if="current !== undefined" class="text-ink" :class="wrap ? wrapClass : undefined">{{ current }}</span>
    <slot />
  </nav>
</template>

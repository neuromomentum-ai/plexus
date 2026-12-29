<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { wrapClass } from '../style'

/** The crumb of a base or a skill by its name: a link to its page, or text where a name such as `new` has none. */
defineProps<{ name: string; to: RouteLocationRaw | null }>()
</script>

<template>
  <RouterLink v-if="to !== null" :to="to" class="font-mono text-[13px] text-muted no-underline" :class="wrapClass">{{ name }}</RouterLink>
  <span v-else class="font-mono text-[13px] text-muted" :class="wrapClass">{{ name }}</span>
</template>

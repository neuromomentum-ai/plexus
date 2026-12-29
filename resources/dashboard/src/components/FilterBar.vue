<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { secondaryLinkOf } from '../style'

defineProps<{ clear: RouteLocationRaw }>()
const emit = defineEmits<{ show: [] }>()
</script>

<template>
  <!-- The filter of a list page: the page's choices in the slot, then Show, and Clear, which leads to the list unfiltered. -->
  <form class="flex flex-wrap items-end gap-x-4 gap-y-3 rounded-xl border border-line bg-surface px-[18px] py-4" @submit.prevent="emit('show')">
    <slot />
    <div class="flex gap-2">
      <button type="submit" class="primary-action h-9 px-4">Show</button>
      <RouterLink :to="clear" :class="secondaryLinkOf('h-9')">
        Clear
      </RouterLink>
    </div>
  </form>
</template>

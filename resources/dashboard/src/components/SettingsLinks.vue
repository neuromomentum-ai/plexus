<script setup lang="ts">
import { SETTINGS } from '../settings/page'
import { nameLink } from '../style'

/** The row of links to a page's sections, with the one in sight marked. A press is told, not followed. */
defineProps<{ sections: readonly { id: string; words: string }[]; current: number }>()
const emit = defineEmits<{ go: [id: string] }>()
</script>

<template>
  <nav :aria-label="SETTINGS.sectionsName" class="border-b border-line bg-ground py-3">
    <ul role="list" class="m-0 flex list-none flex-wrap gap-x-5 gap-y-1 p-0">
      <li v-for="(section, at) in sections" :key="section.id">
        <a
          :href="`#${section.id}`"
          :aria-current="at === current ? 'location' : undefined"
          :class="at === current ? [nameLink, 'underline-offset-4'] : 'font-medium text-ink no-underline'"
          @click.prevent="emit('go', section.id)"
        >
          {{ section.words }}
        </a>
      </li>
    </ul>
  </nav>
</template>

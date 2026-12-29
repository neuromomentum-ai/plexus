<script setup lang="ts" generic="T extends { id: number; number: number; hash: string; state: string; flow: { slug: string; name: string } }">
import { canvasPlace } from '../navigation'
import { holderName } from '../skills/words'
import { wrapClass } from '../style'
import StateBadge from './StateBadge.vue'
import VersionHash from './VersionHash.vue'

defineProps<{ holders: readonly T[]; words: (holder: T) => { text: string; warn: boolean } }>()
</script>

<template>
  <!-- The versions that hold a skill or a base, a rule between two: the way to each one's canvas, its hash, its state,
       and what its copy comes to beside the library's, in the warning ink when the page's words say so. -->
  <ul role="list" class="m-0 list-none p-0">
    <li v-for="version in holders" :key="version.id" class="flex flex-wrap items-center gap-x-3 gap-y-1.5 border-b border-line px-6 py-3 last:border-b-0">
      <RouterLink :to="canvasPlace(version.flow.slug, version.number)" class="font-semibold text-ink no-underline hover:text-accent" :class="wrapClass">
        {{ holderName(version) }}
      </RouterLink>
      <VersionHash :hash="version.hash ?? null" />
      <StateBadge :state="version.state" />
      <span class="min-w-0 flex-[1_1_200px]" :class="words(version).warn ? 'text-warn-ink' : 'text-muted'">{{ words(version).text }}</span>
    </li>
  </ul>
</template>

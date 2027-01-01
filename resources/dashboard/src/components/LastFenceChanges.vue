<script setup lang="ts">
import { fenceLines, FENCES } from '../fences/page'
import type { Change } from '../types'
import LastChanges from './LastChanges.vue'

/** "Its last changes" of a flow's settings, with the way to all of them; the caller draws the box. */
defineProps<{ id: string; level: 2 | 3; slug: string; changes: Change[]; currency: string }>()
</script>

<template>
  <LastChanges
    :id="id"
    :level="level"
    :all="{ to: { name: 'settings-changes', params: { slug } }, text: FENCES.all }"
    :none="FENCES.noChange"
    :lines="fenceLines(changes, currency)"
  />
</template>

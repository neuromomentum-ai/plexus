<script setup lang="ts" generic="T extends Holder">
import type { Holder } from '../types'
import { panelWordsClass } from '../style'
import HeadedPanel from './HeadedPanel.vue'
import HolderRows from './HolderRows.vue'

/** "Versions that hold it" of a skill or a knowledge base, on its page and beside its form: its lead, then the holders or the sentence of none. */
defineProps<{ id: string; lead: string; holders: readonly T[]; words: (holder: T) => { text: string; warn: boolean } }>()
</script>

<template>
  <HeadedPanel :id="id" heading="Versions that hold it" :lead="lead">
    <p v-if="holders.length === 0" :class="panelWordsClass">No version holds it yet.</p>
    <HolderRows v-else :holders="holders" :words="words" />
  </HeadedPanel>
</template>

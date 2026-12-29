<script setup lang="ts">
import { SETTINGS } from '../settings/page'
import type { CatalogEntry } from '../types'
import { defaultChipClass, monoClass } from '../style'

/** A model's name in Settings with its marks, drawn with no element around them. */
defineProps<{ model: CatalogEntry }>()
</script>

<template>
  <span :class="[monoClass, model.off ? '' : 'font-semibold']">{{ model.model }}</span>
  <span v-if="model.default" :class="[defaultChipClass, 'ml-1.5']">{{ SETTINGS.isDefault }}</span>
  <span v-if="model.off" class="ml-1.5">{{ SETTINGS.turnedOff }}</span>
</template>

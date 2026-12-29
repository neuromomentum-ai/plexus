<script setup lang="ts">
import { modelBackLabel, offersBack, SETTINGS } from '../settings/page'
import type { CatalogEntry } from '../types'
import { settingsButtonClass } from '../style'

/** The buttons of a model's row in Settings, drawn with no element around them. */
defineProps<{ model: CatalogEntry }>()
const emit = defineEmits<{ on: []; edit: []; remove: []; back: [] }>()
</script>

<template>
  <button v-if="model.off" type="button" :class="settingsButtonClass" :aria-label="`${SETTINGS.turnOn} ${model.model}`" @click="emit('on')">{{ SETTINGS.turnOn }}</button>
  <template v-else>
    <button type="button" :class="settingsButtonClass" :aria-label="`${SETTINGS.edit} ${model.model}`" @click="emit('edit')">{{ SETTINGS.edit }}</button>
    <button v-if="model.added" type="button" :class="settingsButtonClass" :aria-label="`${SETTINGS.remove} ${model.model}`" @click="emit('remove')">{{ SETTINGS.remove }}</button>
    <button v-else-if="offersBack(model)" type="button" :class="settingsButtonClass" :aria-label="`${modelBackLabel(model)}: ${model.model}`" @click="emit('back')">{{ modelBackLabel(model) }}</button>
  </template>
</template>

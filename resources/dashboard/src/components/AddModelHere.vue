<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { get } from '../api'
import { SETTINGS } from '../settings/page'
import type { PlexusSettings, Registry } from '../types'
import AddModel from './AddModel.vue'
import { MODEL_WORDS } from './fields/model'
import { errorClass, noteClass } from './fields/style'

/**
 * "Add a model" beside a node's model, for one who may change the settings: it reads the settings for their stamp, opens
 * Settings' own dialog and says the model added. A stale save is said and the settings are read again once.
 */
const props = defineProps<{ registry: Registry | null }>()
const emit = defineEmits<{ added: [model: string, provider: string] }>()

const may = computed(() => props.registry?.can?.configure === true)
const settings = ref<PlexusSettings | null>(null)
const dialog = ref<InstanceType<typeof AddModel> | null>(null)
const button = ref<HTMLButtonElement | null>(null)
const alert = ref<string | null>(null)
let reading = false

/** The settings as they are now; null when they could not be read, which is said. */
async function read(): Promise<PlexusSettings | null> {
  try {
    settings.value = await get<PlexusSettings>('settings')
  } catch {
    settings.value = null
    alert.value = MODEL_WORDS.settingsUnread
  }

  return settings.value
}

async function open(): Promise<void> {
  if (reading) {
    return
  }

  reading = true
  alert.value = null
  // Read at each opening: a model added here changes the stamp.
  const now = await read()
  reading = false

  if (now === null) {
    return
  }
  if (!now.migrated) {
    alert.value = SETTINGS.unmigrated

    return
  }

  await nextTick()
  // The dialog gives the focus back to what had it when it opened: this button.
  button.value?.focus()
  await dialog.value?.open()
}

async function stale(sentence: string): Promise<void> {
  alert.value = sentence
  await read()
}
</script>

<template>
  <div v-if="may" class="flex min-w-0 flex-col gap-1">
    <button
      ref="button"
      type="button"
      class="h-8 cursor-pointer self-start rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
      @click="open"
    >
      {{ SETTINGS.addModel }}
    </button>
    <p v-if="alert !== null" role="alert" :class="errorClass">
      <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
      <span class="min-w-0 [overflow-wrap:anywhere]">{{ alert }}</span>
    </p>
    <AddModel v-if="settings !== null" ref="dialog" :providers="settings.providers" :stamp="settings.stamp" @saved="(_words: string, model: string, provider: string) => emit('added', model, provider)" @stale="stale" />
  </div>
  <p v-else :class="[noteClass, 'text-muted']">{{ MODEL_WORDS.addedByOthers }}</p>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import type { KeptForm } from '../drafts/form'
import type { ResourceState } from '../resource'
import type { SaveWords, StaleWords } from '../saveState'
import AlertLine from './AlertLine.vue'
import InfoNote from './InfoNote.vue'
import KeptFields from './KeptFields.vue'
import KeptFoot from './KeptFoot.vue'
import KeptPage from './KeptPage.vue'
import LibraryBack from './LibraryBack.vue'
import SaveFoot from './SaveFoot.vue'
import StaleRow from './StaleRow.vue'

/** A page of one writing form: its head, the form in a card under the line of kept edits, and what a save says. */
defineProps<{
  kept: Pick<KeptForm<unknown>, 'place' | 'kept' | 'held' | 'line' | 'lineSays' | 'waits' | 'alone' | 'asks' | 'drawn' | 'resume' | 'discard'>
  place: { state: ResourceState; sentence: string | null }
  heading: string
  note?: string
  alert: string | null
  stale: boolean
  pageHref: string | null
  busy: boolean
  overwriting: boolean
  whose: string
  saveWords: SaveWords
  staleWords: StaleWords
  back: { to: string; text: string } | null
  done?: string | null
}>()

const emit = defineEmits<{ submit: []; overwrite: []; cancel: [] }>()

const alertBox = ref<InstanceType<typeof AlertLine> | null>(null)

defineExpose({ alertElement: (): HTMLElement | null => alertBox.value?.$el ?? null })
</script>

<template>
  <!-- The page of a writing form is at most 880 px wide, from the frame's left edge. -->
  <div class="flex w-full max-w-[880px] min-w-0 flex-col gap-5">
    <div class="flex flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
        <slot name="crumbs" />
      </nav>
      <h1 class="m-0 text-2xl font-bold leading-8">{{ heading }}</h1>
      <slot name="lead" />
    </div>

    <KeptPage :form="kept" :state="place.state" :missing="place.sentence" :forbidden="place.sentence" :done="done">
      <form v-if="!kept.alone.value" :key="kept.drawn.value" class="m-0 min-w-0" novalidate @submit.prevent="emit('submit')">
        <KeptFields :form="kept">
          <div class="flex min-w-0 flex-col gap-5 rounded-xl border border-line bg-surface px-6 py-5 max-sm:px-4">
            <slot />
          </div>

          <!-- What a save changes, and what it does not. -->
          <InfoNote v-if="note !== undefined">{{ note }}</InfoNote>

          <AlertLine v-if="alert !== null" ref="alertBox">{{ alert }}</AlertLine>

          <!-- After a save refused because another saved meanwhile. Beside the alert, not in it: the alert is said once, these stay to be used. -->
          <StaleRow v-if="stale" :href="pageHref" :busy="busy" :overwriting="overwriting" :words="staleWords" @overwrite="emit('overwrite')" />

          <template #foot>
            <SaveFoot :off="kept.waits.value" :busy="busy" :overwriting="overwriting" :whose="whose" :words="saveWords" @cancel="emit('cancel')">
              <KeptFoot :form="kept" />
            </SaveFoot>
            <slot name="after-foot" />
          </template>
        </KeptFields>
      </form>
    </KeptPage>

    <LibraryBack v-if="back !== null" :to="back.to" :text="back.text" />
  </div>
</template>

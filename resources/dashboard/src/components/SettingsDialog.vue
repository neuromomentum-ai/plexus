<script setup lang="ts">
import { ref } from 'vue'
import { accentButton38Class, failBoxClass } from '../style'
import type { Modal } from './modal'
import ModalDialog from './ModalDialog.vue'

/** A form in a dialog 512 px wide: its heading and lead, its fields in the slot, what was refused, and Cancel beside the save. */
defineProps<{ modal: Modal; id: string; heading: string; lead: string; said: readonly string[]; cancel: string; save: string }>()
const emit = defineEmits<{ submit: [] }>()

const alertBox = ref<HTMLElement | null>(null)
/** The refusal's box, for the focus; null while nothing stands in it. */
defineExpose({ alertBox })
</script>

<template>
  <ModalDialog :modal="modal" :labelled-by="`${id}-heading`" width="w-[min(calc(100vw-2rem),512px)]">
    <form class="flex min-w-0 flex-col gap-4 p-6 max-sm:p-4" novalidate @submit.prevent="emit('submit')">
      <div class="flex flex-col gap-1">
        <h2 :id="`${id}-heading`" class="m-0 text-lg font-bold leading-[26px] [overflow-wrap:anywhere]">{{ heading }}</h2>
        <p class="m-0 text-muted">{{ lead }}</p>
      </div>

      <slot />

      <!-- The refusal; focus is moved to it. -->
      <div v-if="said.length > 0" ref="alertBox" role="alert" tabindex="-1" :class="[failBoxClass, 'min-w-0']">
        <p v-for="(line, at) in said" :key="at" class="m-0 [overflow-wrap:anywhere]">{{ line }}</p>
      </div>

      <div class="flex flex-wrap justify-end gap-2.5">
        <button
          type="button"
          :aria-disabled="modal.busy.value ? 'true' : undefined"
          class="h-[38px] cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-semibold text-ink"
          @click="modal.dismiss"
        >
          {{ cancel }}
        </button>
        <button type="submit" :aria-disabled="modal.busy.value ? 'true' : undefined" :class="accentButton38Class">{{ save }}</button>
      </div>
    </form>
  </ModalDialog>
</template>

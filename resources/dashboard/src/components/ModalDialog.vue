<script setup lang="ts">
import { DIALOG_CLASS, DIALOG_WIDTH, type Modal } from './modal'

/** The `<dialog>` of a useModal dialog, its contents drawn only while it is shown. The modal's own `dialog` ref is this element. */
const props = withDefaults(defineProps<{ modal: Modal; labelledBy: string; describedBy?: string; width?: string }>(), { describedBy: undefined, width: DIALOG_WIDTH })
const { dialog, shown, cancel, closed } = props.modal
</script>

<template>
  <dialog ref="dialog" :class="[DIALOG_CLASS, width]" :aria-labelledby="labelledBy" :aria-describedby="describedBy" @cancel="cancel" @close="closed">
    <template v-if="shown"><slot /></template>
  </dialog>
</template>

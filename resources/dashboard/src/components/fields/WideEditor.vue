<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, useId } from 'vue'
import { areaWide, borderOf, errorClass, noteClass } from './style'
import { counted } from './wide'

/**
 * One text, opened in a dialog. It holds nothing: the field owns the text and is told of every keystroke in `input`, so
 * closing the dialog loses nothing. When it closes, the focus goes back to what had it.
 */
const props = defineProps<{
  heading: string
  /** The field's help, said under the heading, or none. */
  help: string | null
  /** The field's changed line, said under the text, or none. */
  changed: string | null
  /** The field's error, said under the text, or none. */
  error: string | null
  text: string
  /** Fixed-width type, for JSON. */
  mono?: boolean
  /** The field's own count, said under the text in place of characters and lines; past its limit in the failing ink. */
  count?: (text: string) => { text: string; over: boolean }
}>()

const emit = defineEmits<{ input: [value: string]; opened: []; closed: [] }>()

const ids = useId()
const dialog = ref<HTMLDialogElement | null>(null)
// The dialog's contents exist only while it is open: a closed dialog holds no second copy of a text of fifty thousand characters.
const shown = ref(false)
let opener: Element | null = null
// Whether a press began on the backdrop (the dialog element itself): a text selected by dragging out of the box ends there too, and must not close it.
let pressedBeside = false

const length = computed(() => props.count?.(props.text) ?? { text: counted(props.text), over: false })
const described = computed(
  () =>
    [
      props.help === null ? '' : `${ids}-help`,
      props.count === undefined ? '' : `${ids}-count`,
      props.changed === null ? '' : `${ids}-changed`,
      props.error === null ? '' : `${ids}-error`,
    ]
      .filter((part) => part !== '')
      .join(' ') || undefined,
)

async function open(): Promise<void> {
  opener = document.activeElement
  shown.value = true
  await nextTick()
  dialog.value?.showModal()
  emit('opened')
}

function closed(): void {
  shown.value = false
  emit('closed')

  if (opener instanceof HTMLElement && opener.isConnected) {
    opener.focus()
  }

  opener = null
}

function pressed(event: MouseEvent): void {
  pressedBeside = event.target === dialog.value
}

function clicked(event: MouseEvent): void {
  if (pressedBeside && event.target === dialog.value) {
    dialog.value?.close()
  }

  pressedBeside = false
}

onBeforeUnmount(() => {
  // The field is drawn again (a discard, another version): a dialog left open would hold the page inert.
  if (dialog.value?.open === true) {
    opener = null
    dialog.value.close()
  }
})

defineExpose({ open })
</script>

<template>
  <dialog ref="dialog" class="wide-editor" :aria-labelledby="`${ids}-heading`" @close="closed" @mousedown="pressed" @click="clicked">
    <div v-if="shown" class="box-border flex h-full min-h-0 flex-col gap-2 p-4">
      <h2 :id="`${ids}-heading`" class="m-0 text-base font-semibold leading-6 text-ink">{{ heading }}</h2>
      <p v-if="help !== null" :id="`${ids}-help`" :class="[noteClass, 'text-muted']">{{ help }}</p>
      <!-- A field that draws its own editor gives it here, in the place of the dialog's text, named and described as that text is. -->
      <slot v-if="$slots.default" :labelled-by="`${ids}-heading`" :described-by="described" />
      <textarea
        v-else
        :value="text"
        :aria-labelledby="`${ids}-heading`"
        :aria-describedby="described"
        :aria-invalid="error === null ? undefined : 'true'"
        :spellcheck="mono ? false : undefined"
        :autocomplete="mono ? 'off' : undefined"
        :class="[areaWide, mono ? 'font-mono text-[13px] leading-5' : 'text-[15px] leading-6', borderOf(error !== null)]"
        @input="emit('input', ($event.target as HTMLTextAreaElement).value)"
      ></textarea>
      <p v-if="changed !== null" :id="`${ids}-changed`" :class="[noteClass, 'flex items-start gap-1.5 text-warn-ink']">
        <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none"><circle cx="7" cy="7" r="3.5" class="fill-warn" /></svg>
        <span class="min-w-0 [overflow-wrap:anywhere]">{{ changed }}</span>
      </p>
      <p v-if="error !== null" :id="`${ids}-error`" role="alert" :class="errorClass">
        <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
        <span class="min-w-0 [overflow-wrap:anywhere]">{{ error }}</span>
      </p>
      <div class="flex items-center justify-between gap-3">
        <p :id="count === undefined ? undefined : `${ids}-count`" :class="['m-0 text-[13px] leading-[18px]', length.over ? 'font-medium text-fail-ink' : 'text-muted']">{{ length.text }}</p>
        <button type="button" class="h-8 cursor-pointer rounded-lg border border-solid border-ink bg-ink px-4 font-medium text-surface" @click="dialog?.close()">Done</button>
      </div>
    </div>
  </dialog>
</template>

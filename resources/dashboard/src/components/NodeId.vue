<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { borderOf, controlClass, errorClass, labelClass } from './fields/style'

/**
 * A node's id, as a field with a button of its own: the id changes when the button is pressed (or Enter is), not at each
 * keystroke. `rename` answers the sentence when the id is refused, else null; the sentence is said under the field
 * until the field is edited.
 */
const props = defineProps<{ id: string; rename: (to: string) => string | null }>()

const text = ref(props.id)
const problem = ref<string | null>(null)
const input = ref<HTMLInputElement | null>(null)
const ids = useId()
const errorId = `${ids}-error`
const sameId = `${ids}-same`
const same = computed(() => text.value === props.id)
/** Whether the inert button was pressed since the field was last edited: the reason is then shown, not only said. */
const pressed = ref(false)

function submit(): void {
  if (same.value) {
    pressed.value = true
  } else {
    problem.value = props.rename(text.value)
  }
}

defineExpose({ focus: () => input.value?.focus() })
</script>

<template>
  <form class="flex min-w-0 flex-col gap-1" @submit.prevent="submit">
    <label :for="`${ids}-field`" :class="labelClass">Id</label>
    <div class="flex min-w-0 items-start gap-2">
      <input
        :id="`${ids}-field`"
        ref="input"
        v-model="text"
        type="text"
        spellcheck="false"
        autocomplete="off"
        autocapitalize="off"
        :aria-describedby="problem !== null ? errorId : undefined"
        :aria-invalid="problem !== null ? 'true' : undefined"
        :class="[controlClass, borderOf(problem !== null), 'flex-1 font-mono text-[13px]']"
        @input="problem = null; pressed = false"
      />
      <button
        type="submit"
        :aria-disabled="same ? 'true' : undefined"
        :aria-describedby="same ? sameId : undefined"
        class="h-8 flex-none rounded-lg border border-solid px-3 font-medium"
        :class="same ? 'cursor-not-allowed border-line-strong bg-badge text-muted' : 'cursor-pointer border-line-strong bg-surface text-ink'"
      >
        Rename
      </button>
    </div>
    <p v-if="problem !== null" :id="errorId" role="alert" :class="errorClass">
      <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
      <span class="min-w-0 [overflow-wrap:anywhere]">{{ problem }}</span>
    </p>
    <p v-if="same" :id="sameId" :class="pressed ? 'm-0 min-w-0 text-[13px] leading-[18px] text-muted [overflow-wrap:anywhere]' : 'sr-only'">The id is the same: type another to rename.</p>
  </form>
</template>

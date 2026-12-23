<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { borderedOffClass, borderedOnClass, borderOf, controlClass, labelClass } from './fields/style'
import ErrorLine from './ErrorLine.vue'
import { wrapClass } from '../style'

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
        :class="same ? borderedOffClass : borderedOnClass"
      >
        Rename
      </button>
    </div>
    <ErrorLine v-if="problem !== null" :id="errorId" role="alert">{{ problem }}</ErrorLine>
    <p v-if="same" :id="sameId" :class="pressed ? [wrapClass, 'm-0 text-[13px] leading-[18px] text-muted'] : 'sr-only'">The id is the same: type another to rename.</p>
  </form>
</template>

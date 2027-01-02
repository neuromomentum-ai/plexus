<script setup lang="ts">
import { computed } from 'vue'
import { formLabelClass, inputBoxClass } from '../style'
import ErrorLine from './ErrorLine.vue'
import { ariaInvalid } from './fields/ids'
import { borderOf, fieldHelpClass, shortClass } from './fields/style'

/** A field of a dialog: its label, a short box for a number, or one of `rows` lines for a text, and its help, which gives way to its faults. */
const props = defineProps<{ id: string; label: string; help: string; faults: readonly string[]; whole?: boolean; rows?: number }>()
const typed = defineModel<string>({ required: true })

const shared = computed(() => ({ id: props.id, autocomplete: 'off', 'aria-invalid': ariaInvalid(props.faults), 'aria-describedby': `${props.id}-help` }))
const boxClass = computed(() => [inputBoxClass, borderOf(props.faults.length > 0)])
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <label :for="id" :class="formLabelClass">{{ label }}</label>
    <textarea v-if="rows" v-bind="shared" v-model="typed" :rows="rows" :class="[boxClass, 'w-full resize-y py-2']"></textarea>
    <input v-else v-bind="shared" v-model="typed" type="text" :inputmode="whole ? 'numeric' : 'decimal'" :class="[boxClass, 'h-9', shortClass]" />
    <p v-if="faults.length === 0" :id="`${id}-help`" :class="fieldHelpClass">{{ help }}</p>
    <!-- The fault of what is typed, or the server's refusal, in the help's place. -->
    <div v-else :id="`${id}-help`" class="flex min-w-0 flex-col gap-1">
      <ErrorLine v-for="(line, at) in faults" :key="at">{{ line }}</ErrorLine>
    </div>
  </div>
</template>

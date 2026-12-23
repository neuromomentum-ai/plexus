<script setup lang="ts">
import type { Field } from '../../types'
import FieldBox from './FieldBox.vue'
import StoredOnly from './StoredOnly.vue'
import { borderOf, controlClass } from './style'
import { drawsStored, textFrom, textShown } from './values'
import { useStored } from './stored'

/**
 * A regular expression with its delimiters, as the server compiles it; a stored one that is no text is shown as stored.
 * `refused` draws the box in its fault state, for a sentence said under it by its holder.
 */
const props = defineProps<{ field: Field; value: unknown; id: string; describedBy: string; refused?: boolean }>()
const emit = defineEmits<{ update: [value: unknown] }>()

const { stored, restart } = useStored(!drawsStored('pattern', props.value), () => emit('update', undefined))

</script>

<template>
  <StoredOnly v-if="stored" :id="id" :label="field.label" :value="value" :problems="[]" @restart="restart" />
  <FieldBox v-else :id="id" :label="field.label">
    <input
      :id="id"
      type="text"
      :value="textShown(value)"
      :aria-describedby="describedBy || undefined"
      :aria-invalid="refused === true ? 'true' : undefined"
      spellcheck="false"
      autocomplete="off"
      autocapitalize="off"
      :class="[controlClass, borderOf(refused === true), 'font-mono text-[13px]']"
      @input="emit('update', textFrom(($event.target as HTMLInputElement).value))"
    />
  </FieldBox>
</template>

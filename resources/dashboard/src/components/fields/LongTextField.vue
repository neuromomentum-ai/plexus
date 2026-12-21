<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import type { Field } from '../../types'
import { useGrowing } from './grow'
import Note from './Note.vue'
import { areaClass, borderOf, labelClass, wideButtonClass } from './style'
import { areaText, textFrom, textNote } from './values'
import { wideHeading } from './wide'
import WideEditor from './WideEditor.vue'

/**
 * `nodeId`, `help` and `changed` are what the wide view says of the field: the node it is of, its help and its changed
 * line. `refused` draws the box in its fault state, for a sentence said under it by its holder.
 */
const props = defineProps<{ field: Field; value: unknown; id: string; describedBy: string; nodeId: string; help: string | null; changed: string | null; refused?: boolean }>()
const emit = defineEmits<{ update: [value: unknown] }>()

const area = ref<HTMLTextAreaElement | null>(null)
const wide = ref<InstanceType<typeof WideEditor> | null>(null)
// While the wide view is open the text is not measured: the field behind it is not seen, and a long text is costly to measure on each keystroke.
const measured = ref(true)
const { fit } = useGrowing(area)

// Another value than the one typed (another node's, or an undone edit) is a text of another height.
watch(
  () => props.value,
  () => {
    if (measured.value) {
      void nextTick(fit)
    }
  },
)

const note = computed(() => textNote(props.value))
const noteId = `${props.id}-note`
const described = computed(() => [props.describedBy, note.value === null ? '' : noteId].filter((part) => part !== '').join(' ') || undefined)

/** What typing the text does, here or in the wide view: the field's value is the text, or nothing when it is emptied. */
function edit(text: string): void {
  emit('update', textFrom(text))
}

function typed(event: Event): void {
  edit((event.target as HTMLTextAreaElement).value)
  fit()
}

function closed(): void {
  measured.value = true
  void nextTick(fit)
}
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <div class="flex items-center justify-between gap-2">
      <label :for="id" :class="labelClass">{{ field.label }}</label>
      <button type="button" :class="wideButtonClass" @click="wide?.open()">Open{{ ' ' }}<span class="sr-only">{{ field.label }}{{ ' ' }}</span>wide</button>
    </div>
    <!-- Body font, and Tab leaves it: nothing here handles a key. -->
    <textarea
      :id="id"
      ref="area"
      rows="4"
      :value="areaText(value)"
      :aria-describedby="described"
      :aria-invalid="refused === true ? 'true' : undefined"
      :class="[areaClass, borderOf(refused === true)]"
      @input="typed"
    ></textarea>
    <Note v-if="note !== null" :id="noteId" :text="note" />
    <WideEditor
      ref="wide"
      :heading="wideHeading(nodeId, field.label)"
      :help="help"
      :changed="changed"
      :error="null"
      :text="areaText(value)"
      @input="edit"
      @opened="measured = false"
      @closed="closed"
    />
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import AlsoStored from './fields/AlsoStored.vue'
import { reportInvalid } from './fields/faults'
import { KEPT_TEXT, keptText, type Part } from './fields/keptText'
import { useWithoutBox } from './fields/unsent'
import type { StoredEntry } from './fields/values'
import WarnLine from './WarnLine.vue'

/**
 * The texts of a part of a form that no box of it shows, each with "Remove"; the form is at fault while there is one. The ids
 * of its boxes begin with `stem`, and `part` is asked for once there is a text. `owner` names the check or the guard chosen:
 * its texts, all of them or those `owns` takes, go as another is.
 */
const props = defineProps<{ id: string; stem: string; part: () => Part; owner?: () => unknown; owns?: (path: string) => boolean }>()
const emit = defineEmits<{ invalid: [invalid: boolean] }>()

const { texts: kept, remove: takeOut } = useWithoutBox(
  () => props.stem,
  () => props.owner?.(),
  (path) => props.owns?.(path) ?? true,
)
const texts = computed(() => [...kept.value].map(([path, text]) => ({ path, ...keptText(path, text, kept.value, props.part()) })))
const groups = computed(() => texts.value.map(({ path, name, sentence, typed }) => ({ help: sentence, entries: [{ path: [path], value: typed, typed: { text: typed, remove: KEPT_TEXT.remove(name) } }] as StoredEntry[] })))

reportInvalid(() => texts.value.length > 0, (invalid) => emit('invalid', invalid))

/** The name of the text removed last. */
const removed = ref<string | null>(null)
const box = ref<HTMLElement | null>(null)

/** After the last text the focus goes to the line that says it removed. */
function remove(path: string[]): void {
  removed.value = texts.value.find((one) => one.path === path[0])?.name ?? null
  takeOut(path[0]!)

  if (texts.value.length === 0) {
    void nextTick(() => box.value?.querySelector<HTMLElement>(':scope > p')?.focus())
  }
}
</script>

<template>
  <div ref="box" data-kept-texts :class="texts.length > 0 || removed !== null ? 'flex min-w-0 flex-col gap-1' : 'contents'">
    <AlsoStored :id="id" :label="KEPT_TEXT.label" :help="null" :entries="[]" :more="groups" @remove="remove" />
    <!-- There from the start, so that a screen reader hears a removal; after the last one the focus says it instead. -->
    <div role="status" :class="removed === null || texts.length === 0 ? 'sr-only' : ''"><WarnLine v-if="removed !== null && texts.length > 0" :warn="false">{{ KEPT_TEXT.removed(removed) }}</WarnLine></div>
    <WarnLine v-if="removed !== null && texts.length === 0" tabindex="-1" :warn="false">{{ KEPT_TEXT.removed(removed) }}</WarnLine>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import AlsoStored from './fields/AlsoStored.vue'
import { reportInvalid } from './fields/faults'
import { KEPT_TEXT, keptText, type Part } from './fields/keptText'
import { useWithoutBox } from './fields/unsent'
import type { StoredEntry } from './fields/values'
import WarnLine from './WarnLine.vue'

/**
 * The texts of a part of a form that no box of it shows, each with "Remove"; the form is at fault while there is one. The ids of
 * its boxes begin with `stem`. As `owner`, the check or the guard chosen, is another, its texts go, or those `owns` takes; as
 * `again` is another, they are looked for again. `check` is the number of the check they stand under.
 */
const props = defineProps<{ id: string; stem: string; part: () => Part; owner?: () => unknown; owns?: (path: string) => boolean; again?: () => unknown; check?: number }>()
const emit = defineEmits<{ invalid: [invalid: boolean] }>()

const { texts: kept, remove: takeOut } = useWithoutBox(
  () => props.stem,
  () => props.owner?.(),
  (path) => props.owns?.(path) ?? true,
  () => props.again?.(),
)
const texts = computed(() => {
  const said = [...kept.value].map(([path, text]) => ({ path, ...keptText(path, text, kept.value, props.part()) }))

  return said.map((one) => {
    const alike = said.filter(({ name }) => name === one.name)

    return { ...one, order: KEPT_TEXT.order(alike.indexOf(one) + 1, alike.length) }
  })
})
const groups = computed(() => texts.value.map(({ path, name, order, sentence, typed }) => ({ help: sentence, entries: [{ path: [path], value: typed, typed: { text: typed, remove: KEPT_TEXT.remove(name, order, props.check ?? null) } }] as StoredEntry[] })))

reportInvalid(() => texts.value.length > 0, (invalid) => emit('invalid', invalid))

/** The sentence that says the last removal. */
const removed = ref<string | null>(null)
const box = ref<HTMLElement | null>(null)

/** After the last text the focus goes to the line that says it removed. */
function remove(path: string[]): void {
  const gone = texts.value.find((one) => one.path === path[0])

  removed.value = gone === undefined ? null : KEPT_TEXT.removed(gone.name, gone.order)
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
    <div role="status" :class="removed === null || texts.length === 0 ? 'sr-only' : ''"><WarnLine v-if="removed !== null && texts.length > 0" :warn="false">{{ removed }}</WarnLine></div>
    <WarnLine v-if="removed !== null && texts.length === 0" tabindex="-1" :warn="false">{{ removed }}</WarnLine>
  </div>
</template>

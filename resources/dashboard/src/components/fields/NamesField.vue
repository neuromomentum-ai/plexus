<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, onUpdated, ref, type ComponentPublicInstance } from 'vue'
import { optionsOf, type Option, type OptionContext } from '../../registry'
import type { OptionLine } from '../../skills/words'
import type { Field } from '../../types'
import Note from './Note.vue'
import { labelClass } from './style'
import { labelParts, namesNote, namesRows, nextNames } from './values'

/**
 * A list of names to tick. `lines`, when given, says a line or two under each option (what a skill brings), tied to its
 * box as its description; a line with `link` ends with the way to the page `linkTo` gives for the option. `code` draws
 * each name in the monospaced face, and what its label says after it in brackets in the muted ink. `offer`, when given,
 * is the whole list to tick in place of what the field's `options` name, and `none` what is said when it is empty.
 */
const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  context: OptionContext
  lines?: (value: string, ticked: boolean) => OptionLine[]
  linkTo?: (value: string) => { name: string; params: Record<string, string> } | null
  linkText?: string
  code?: boolean
  offer?: Option[]
  none?: string
}>()
const emit = defineEmits<{ update: [value: unknown] }>()

const note = computed(() => namesNote(props.value))
const noteId = `${props.id}-note`
const noneId = `${props.id}-none`
const rows = computed(() =>
  namesRows(
    props.value,
    props.offer ?? optionsOf(props.field, props.context),
    props.offer === undefined ? props.field.options : undefined,
    props.offer === undefined ? undefined : 'not ticked above',
  ).map((row) => ({
    ...row,
    parts: labelParts(row),
    lines: props.lines?.(row.value, row.ticked) ?? [],
  })),
)

// What is said of an empty list of "Given at once" (the one with an `offer`) describes the group too, so one who reaches it by its name hears why it holds no tick.
const described = computed(() => [props.describedBy, note.value === null ? '' : noteId, props.offer !== undefined && rows.value.length === 0 ? noneId : ''].filter((part) => part !== '').join(' ') || undefined)

/**
 * The texts kept to three lines that do not fit in them, by option and line: the browser says so (its text is taller
 * than its box), again whenever its box changes size (as on a narrower window), whenever the field is drawn again (its
 * text may have changed in a box of the same size), and once the web fonts have loaded (the text was first laid out in
 * the face drawn while they load, which is wider or narrower).
 */
const cut = ref(new Set<string>())
const watched = new Map<Element, string>()
const measure = (element: Element): void => {
  const key = watched.get(element)
  const over = element.scrollHeight > element.clientHeight + 1

  if (key !== undefined && over !== cut.value.has(key)) {
    const next = new Set(cut.value)

    if (over) {
      next.add(key)
    } else {
      next.delete(key)
    }

    cut.value = next
  }
}
const observer = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver((entries) => entries.forEach((entry) => measure(entry.target)))

function watchCut(element: Element | ComponentPublicInstance | null, key: string): void {
  if (!(element instanceof Element) || watched.get(element) === key) {
    return
  }

  watched.set(element, key)
  observer?.observe(element)
  measure(element)
}

/** Every text still drawn; one no longer in the page is let go, so it never speaks for the key a new one holds. */
const measureAll = (): void =>
  [...watched.keys()].forEach((element) => {
    if (element.isConnected) {
      measure(element)
    } else {
      watched.delete(element)
      observer?.unobserve(element)
    }
  })
const fonts = typeof document === 'undefined' ? undefined : document.fonts

onMounted(() => {
  void fonts?.ready.then(measureAll)
  fonts?.addEventListener('loadingdone', measureAll)
})
onUpdated(measureAll)
onBeforeUnmount(() => {
  observer?.disconnect()
  fonts?.removeEventListener('loadingdone', measureAll)
})
</script>

<template>
  <fieldset :aria-describedby="described" class="m-0 flex min-w-0 flex-col gap-0.5 border-0 p-0">
    <legend :class="[labelClass, 'mb-1 p-0']">{{ field.label }}</legend>
    <Note v-if="note !== null" :id="noteId" :text="note" />
    <p v-if="rows.length === 0" :id="noneId" class="m-0 text-muted">{{ none ?? 'There are no names to choose from.' }}</p>
    <template v-if="lines === undefined">
      <label v-for="(row, i) in rows" :key="row.value" :for="`${id}-${i}`" class="flex min-w-0 cursor-pointer items-start gap-2 py-1">
        <input
          :id="`${id}-${i}`"
          type="checkbox"
          :checked="row.ticked"
          class="mt-0.5 size-4 flex-none cursor-pointer accent-ink"
          @change="emit('update', nextNames(value, row.value, ($event.target as HTMLInputElement).checked))"
        />
        <span v-if="code" class="min-w-0 break-words">
          <span class="font-mono text-[13px]">{{ row.parts.name }}</span>
          <template v-if="row.parts.aside !== null">
            {{ ' ' }}<span class="text-muted">{{ row.parts.aside }}</span>
          </template>
        </span>
        <span v-else class="min-w-0 break-words">{{ row.label }}</span>
      </label>
    </template>
    <!-- Each option with what is said under it, the lines in from the box's edge to where its name begins. -->
    <template v-else>
      <div v-for="(row, i) in rows" :key="row.value" class="flex min-w-0 flex-col gap-0.5 pb-1.5">
        <label :for="`${id}-${i}`" class="flex min-w-0 cursor-pointer items-start gap-2 py-1">
          <input
            :id="`${id}-${i}`"
            type="checkbox"
            :checked="row.ticked"
            :aria-describedby="row.lines.length > 0 ? row.lines.map((_, l) => `${id}-${i}-line-${l}`).join(' ') : undefined"
            class="mt-0.5 size-4 flex-none cursor-pointer accent-ink"
            @change="emit('update', nextNames(value, row.value, ($event.target as HTMLInputElement).checked))"
          />
          <span class="min-w-0 [overflow-wrap:anywhere]">
            <span :class="code ? 'font-mono text-[13px]' : ''">{{ row.parts.name }}</span>
            <template v-if="row.parts.aside !== null">
              {{ ' ' }}<span class="text-muted">{{ row.parts.aside }}</span>
            </template>
          </span>
        </label>
        <!-- Each line's words describe the box; a link after them is beside them, reached on its own, not part of the description. -->
        <div v-if="row.lines.length > 0" class="flex min-w-0 flex-col gap-1 pl-6">
          <p
            v-for="(line, l) in row.lines"
            :key="l"
            class="m-0 flex min-w-0 items-start gap-1.5 text-[13px] leading-[18px]"
            :class="line.warn ? 'text-warn-ink' : 'text-muted'"
          >
            <svg v-if="line.warn" aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none"><circle cx="7" cy="7" r="3.5" class="fill-warn" /></svg>
            <span class="min-w-0 [overflow-wrap:anywhere]">
              <!-- A text that may run long keeps its line breaks and stops after three lines; when it is cut, the way to
                   the skill's page, where the rest is read, stands under it. -->
              <template v-if="line.clamp">
                <span
                  :id="`${id}-${i}-line-${l}`"
                  :ref="(element) => watchCut(element, `${i}:${l}`)"
                  class="line-clamp-3 whitespace-pre-line"
                >{{ line.parts.map((part) => part.text).join('') }}</span>
                <RouterLink v-if="cut.has(`${i}:${l}`) && linkTo?.(row.value)" :to="linkTo!(row.value)!" class="font-medium text-ink underline">{{ linkText }}</RouterLink>
              </template>
              <span v-else :id="`${id}-${i}-line-${l}`"><template v-for="(part, p) in line.parts" :key="p"
                ><span v-if="part.code" class="font-mono text-[12px] text-ink">{{ part.text }}</span
                ><template v-else>{{ part.text }}</template></template
              ></span>
              <template v-if="line.link && !line.clamp && linkTo?.(row.value)">
                {{ ' ' }}<RouterLink :to="linkTo!(row.value)!" class="font-medium text-warn-ink underline">{{ linkText }}</RouterLink>
              </template>
            </span>
          </p>
        </div>
      </div>
    </template>
  </fieldset>
</template>

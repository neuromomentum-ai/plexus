<script setup lang="ts">
import { computed, ref, shallowRef, watch } from 'vue'
import ContextMenu from './ContextMenu.vue'
import RunCost from './RunCost.vue'
import RunStatus from './RunStatus.vue'
import { runCost } from '../format'
import { type CloseHow, item as menuItem } from '../graph/menus'
import { keepsFocus } from '../rows'
import { RUN_STATUS } from '../runs/names'
import { lastAt, lastReason, rowMissedWords, rowNextWords, type Row } from '../schedules/page'
import { TIME } from '../schedules/write'
import { switchWords } from '../triggerWrite'

// `labels`: what each flow is called, by its slug. `plays`: whether the queue lets the times run, as rowsOf takes it.
// `said`: whether the sign above says that it does not.
const props = defineProps<{ rows: Row[]; labels: Map<string, string>; may: boolean; busy?: boolean; plays: boolean; said?: boolean }>()
const emit = defineEmits<{ edit: [slug: string, name: string]; switch: [slug: string, name: string]; remove: [slug: string, name: string] }>()

const CAPTION = 'Times of every flow, the soonest first'
const NO_RUN = 'No run yet'
const OPEN = 'Open the flow'
/** The room between a row's "⋯" and the menu under it. */
const MENU_GAP = 4
const STATE = {
  on: { word: 'On', pill: 'border-solid border-pass-ink text-pass-ink' },
  off: { word: 'Off', pill: 'border-solid border-line-strong text-muted' },
  asleep: { word: 'Asleep', pill: 'border-dashed border-line-strong text-muted' },
} as const
const TONE = { plain: '', muted: 'text-muted', warn: 'text-warn-ink' } as const

const items = computed(() => {
  // A name that is there twice in a flow (a stored name that is not a string comes as none) is told apart by its count.
  const met = new Map<string, number>()

  return props.rows.map((row) => {
    const { flow, entry, state } = row
    const id = `${flow.slug}/${entry.name}`
    const nth = (met.get(id) ?? 0) + 1
    met.set(id, nth)
    const flip = switchWords(entry)
    const called = props.labels.get(flow.slug)
    // Two flows may each hold a time of one name.
    const of = ` of ${called}`
    const next = rowNextWords(row, props.plays, props.said)

    return {
      id,
      key: `${id}/${nth}`,
      flow,
      called,
      entry,
      menu: `Actions for the time ${entry.name}${of}`,
      page: `/flows/${flow.slug}/versions`,
      state: STATE[state],
      warnings: [rowMissedWords(entry), entry.fault].filter((one) => one !== null),
      next: { words: next.words, ink: TONE[next.tone], whole: next.tone === 'plain' },
      last: entry.last === null ? null : { run: entry.last, at: lastAt(entry.last.at), reason: lastReason(entry.last), ink: entry.last.status === RUN_STATUS.failed ? 'text-fail-ink' : '', priced: runCost(entry.last).hidden === null },
      actions:
        props.may && state !== 'asleep'
          ? [
              { action: 'edit', word: TIME.edit as string, label: `${TIME.edit} the time ${entry.name}${of}`, act: () => emit('edit', flow.slug, entry.name) },
              { action: 'switch', word: flip.button, label: `${flip.label}${of}`, act: () => emit('switch', flow.slug, entry.name) },
              { action: 'delete', word: 'Delete', label: `Delete the time ${entry.name}${of}`, act: () => emit('remove', flow.slug, entry.name) },
            ]
          : [],
    }
  })
})

const box = ref<HTMLElement | null>(null)

/** Gives the focus to the first that takes it: what the width hides takes none. */
const focusOne = (of: (HTMLElement | null)[]): boolean =>
  of.some((one) => {
    one?.focus()

    return one !== null && document.activeElement === one
  })

const found = (selector: string): HTMLElement[] => [...(box.value?.querySelectorAll<HTMLElement>(selector) ?? [])]

type Place = { x: number; y: number }

/** The open menu: the row it is of, where it stands in the window, the "⋯" that opened it and where that stood. */
const menu = shallowRef<{ key: string; at: Place; opener: HTMLElement; stood: Place } | null>(null)
/** The row of the open menu, while it is listed and something can be done with it. */
const menuRow = computed(() => items.value.find((row) => row.key === menu.value?.key && row.actions.length > 0) ?? null)

/** The bottom right corner of an element in the page, wherever the page is scrolled to. */
function placeOf(element: HTMLElement): Place {
  const { right, bottom } = element.getBoundingClientRect()

  return { x: right + window.scrollX, y: bottom + window.scrollY }
}

/** A press outside keeps the focus it took. Else the menu's "⋯" gets it, or the list when that is gone or hidden. */
function closeMenu(how: CloseHow): void {
  const was = menu.value
  menu.value = null

  if (was !== null && how !== 'outside') {
    focusOne([was.opener, box.value])
  }
}

function toggleMenu(key: string, opener: HTMLElement): void {
  if (menu.value?.opener === opener) {
    closeMenu('escape')
  } else if (!props.busy) {
    const { right, bottom } = opener.getBoundingClientRect()
    menu.value = { key, at: { x: right, y: bottom + MENU_GAP }, opener, stood: placeOf(opener) }
  }
}

/** Closed first, with the focus on its "⋯": the page gives the focus back to what held it when the act began. */
function choose(action: string): void {
  const chosen = menuRow.value?.actions.find((one) => one.action === action)
  closeMenu('escape')
  chosen?.act()
}

/** The menu is placed once: it closes when its row is gone or its "⋯" has moved, by more than a rounding. */
function checkMenu(): void {
  const is = menu.value

  if (is === null) {
    return
  }

  const { x, y } = placeOf(is.opener)

  if (menuRow.value === null || Math.abs(x - is.stood.x) > 1 || Math.abs(y - is.stood.y) > 1) {
    closeMenu('moved')
  }
}

watch(items, checkMenu, { flush: 'post' })

// The size of the list, and of the page around it: a line or a warning that comes or goes above moves the rows.
watch(menu, (is, _, onCleanup) => {
  const list = box.value

  if (is === null || list === null || typeof ResizeObserver === 'undefined') {
    return
  }

  const observer = new ResizeObserver(checkMenu)
  observer.observe(list)
  observer.observe(list.parentElement!)
  onCleanup(() => observer.disconnect())
})

/** Gives the focus to the first button of a time's row, or to its link when it has none; false when there is no row. */
function focusTime(slug: string, name: string): boolean {
  const rows = found('[data-time]').filter((row) => row.dataset.time === `${slug}/${name}`)

  return focusOne(rows.flatMap((row) => [...row.querySelectorAll<HTMLElement>(row.querySelector('button') === null ? 'a' : 'button')]))
}

/** `holdsFocus`: whether the focus is on the list itself, on nothing in it. */
defineExpose({ focusTime, focusList: () => focusOne([box.value]), holdsFocus: () => document.activeElement === box.value })

const head = 'px-2 py-[7px] font-semibold'
const cell = 'px-2 py-2.5'
const pillClass = 'rounded-full border px-2 text-[13px] font-medium'
// What is typed is shown sign by sign: the code face joins some pairs.
const codeClass = 'font-mono text-[13px] [font-variant-ligatures:none]'
const nameClass = `${codeClass} font-medium`
const buttonClass = 'cursor-pointer border border-solid border-line-strong bg-surface font-medium text-ink'
</script>

<template>
  <section v-bind="keepsFocus" ref="box" aria-label="The times" class="@container/times min-w-0 rounded-xl">
    <!-- By the width of the list itself: a table where every column of it fits, a row's three buttons beside it where
         they fit too and else behind "⋯"; narrower, a card for each time with the same words in one order, two beside
         each other from 640 px, else one under another with larger buttons. -->
    <!-- At a line's break in a timezone and its expression, the dot stays with the one and the other goes on whole. -->
    <div class="relative hidden rounded-xl border border-line bg-surface @min-[900px]/times:block">
      <table class="w-full border-collapse text-sm leading-5">
        <caption class="px-[18px] pb-2 pt-3.5 text-left text-base font-semibold leading-6">{{ CAPTION }}</caption>
        <thead>
          <tr class="text-left text-[13px] text-muted">
            <th scope="col" :class="head" class="pl-[18px]">Flow</th>
            <th scope="col" :class="head">Time</th>
            <th scope="col" :class="head">When</th>
            <th scope="col" :class="head">Next</th>
            <th scope="col" :class="head">Last run</th>
            <th scope="col" :class="head" class="pr-[18px]"><span class="sr-only">Actions</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="{ id, key, flow, called, entry, menu: menuName, page, state, warnings, next, last, actions } in items" :key="key" :data-time="id" class="border-t border-line align-top">
            <td :class="cell" class="min-w-32 @min-[1100px]/times:min-w-36 pl-[18px]"><RouterLink :to="page" class="font-semibold text-ink underline [overflow-wrap:anywhere]">{{ called }}</RouterLink></td>
            <td :class="cell" class="w-[146px] min-w-32 @min-[1100px]/times:w-[200px]">
              <span class="inline-flex max-w-full flex-wrap items-center gap-x-2 gap-y-1">
                <span :class="nameClass" class="min-w-0 [overflow-wrap:anywhere]">{{ entry.name }}</span>
                <span :class="[pillClass, state.pill]">{{ state.word }}</span>
              </span>
            </td>
            <td :class="cell" class="min-w-52 @min-[1100px]/times:min-w-[252px]">
              <span class="font-semibold [overflow-wrap:anywhere]" :class="entry.words === null ? codeClass : ''">{{ entry.words ?? entry.cron }}</span>
              <span class="block text-muted [overflow-wrap:anywhere]">{{ entry.timezone }}<template v-if="entry.words !== null"><span class="whitespace-nowrap">{{ ' ' }}<span class="mx-1">·</span></span> <span :class="codeClass" class="inline-block max-w-full">{{ entry.cron }}</span></template></span>
              <span v-for="warning in warnings" :key="warning" class="mt-1 flex max-w-[60ch] items-start gap-[5px] text-[13px] text-warn-ink">
                <svg aria-hidden="true" width="14" height="14" viewBox="0 0 16 16" class="mt-[3px] flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" /></svg>
                <span class="min-w-0 [overflow-wrap:anywhere]">{{ warning }}</span>
              </span>
              <span v-if="flow.asleep !== null" class="mt-1 block max-w-[60ch] text-[13px] text-muted">{{ flow.asleep }}</span>
            </td>
            <td :class="cell" class="min-w-[156px]"><span :class="[next.ink, next.whole ? 'whitespace-nowrap' : '']">{{ next.words }}</span></td>
            <td :class="cell" class="w-[178px] min-w-40 @min-[1100px]/times:w-auto @min-[1100px]/times:min-w-44">
              <span v-if="last !== null" class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                <RouterLink :to="`/runs/${last.run.id}`" class="whitespace-nowrap font-medium text-ink underline">Run {{ last.run.id }}</RouterLink>
                <RunStatus :status="last.run.status" :expired="last.run.expired" />
                <span class="text-muted">{{ last.at }}<template v-if="last.reason !== ''">{{ ' ' }}<span class="mx-1">·</span> <span :class="last.ink">{{ last.reason }}</span></template><template v-if="last.priced">{{ ' ' }}<span class="mx-1">·</span> <RunCost :run="last.run" /></template></span>
              </span>
              <span v-else class="text-muted">{{ NO_RUN }}</span>
            </td>
            <td class="py-2 pl-2 pr-[18px] text-right">
              <span v-if="actions.length > 0" class="hidden justify-end gap-1.5 whitespace-nowrap @min-[1100px]/times:flex">
                <button v-for="action in actions" :key="action.action" type="button" :aria-label="action.label" :aria-disabled="busy ? 'true' : undefined" :class="buttonClass" class="h-8 rounded-lg px-2.5" @click="action.act">{{ action.word }}</button>
              </span>
              <button
                v-if="actions.length > 0"
                type="button"
                :aria-label="menuName"
                aria-haspopup="menu"
                :aria-expanded="menuRow?.key === key ? 'true' : 'false'"
                :aria-disabled="busy ? 'true' : undefined"
                :class="buttonClass"
                class="h-8 w-8 rounded-lg px-0 @min-[1100px]/times:hidden"
                @click="toggleMenu(key, $event.currentTarget as HTMLElement)"
              >
                <span aria-hidden="true" class="text-lg leading-none">⋯</span>
              </button>
              <RouterLink v-if="flow.asleep !== null" :to="page" :aria-label="`${OPEN} ${called}`" class="inline-block whitespace-nowrap py-0.5 font-medium text-ink underline">{{ OPEN }}</RouterLink>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <ul role="list" :aria-label="CAPTION" class="m-0 grid list-none grid-cols-1 gap-3.5 p-0 @min-[640px]/times:grid-cols-2 @min-[900px]/times:hidden">
      <li v-for="{ id, key, flow, called, entry, page, state, warnings, next, last, actions } in items" :key="key" :data-time="id" class="flex min-w-0 flex-col gap-1.5 rounded-xl border border-line bg-surface px-4 py-3.5">
        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
          <RouterLink :to="page" class="min-w-0 font-semibold text-ink underline [overflow-wrap:anywhere]">{{ called }}</RouterLink>
          <span :class="nameClass" class="min-w-0 [overflow-wrap:anywhere]">{{ entry.name }}</span>
          <span :class="[pillClass, state.pill]">{{ state.word }}</span>
        </div>
        <div class="[overflow-wrap:anywhere]"><span class="font-semibold" :class="entry.words === null ? [codeClass, 'mr-1'] : ''">{{ entry.words ?? entry.cron }}</span>{{ ' ' }}<span class="text-muted">{{ entry.timezone }}<template v-if="entry.words !== null"><span class="whitespace-nowrap">{{ ' ' }}<span class="mx-1">·</span></span> <span :class="codeClass" class="inline-block max-w-full">{{ entry.cron }}</span></template></span></div>
        <span v-for="warning in warnings" :key="warning" class="flex items-start gap-[5px] text-[13px] text-warn-ink">
          <svg aria-hidden="true" width="14" height="14" viewBox="0 0 16 16" class="mt-[3px] flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ warning }}</span>
        </span>
        <span v-if="flow.asleep !== null" class="text-[13px] text-muted">{{ flow.asleep }}</span>
        <div><span class="text-muted">Next:</span>{{ ' ' }}<span :class="next.ink">{{ next.words }}</span></div>
        <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
          <span class="text-muted">Last:</span>
          <template v-if="last !== null">
            <RouterLink :to="`/runs/${last.run.id}`" class="whitespace-nowrap font-medium text-ink underline">Run {{ last.run.id }}</RouterLink>
            <RunStatus :status="last.run.status" :expired="last.run.expired" />
            <span class="text-muted">{{ last.at }}<template v-if="last.reason !== ''">{{ ' ' }}<span class="mx-1">·</span> <span :class="last.ink">{{ last.reason }}</span></template><template v-if="last.priced">{{ ' ' }}<span class="mx-1">·</span> <RunCost :run="last.run" /></template></span>
          </template>
          <span v-else class="text-muted">{{ NO_RUN }}</span>
        </div>
        <div v-if="actions.length > 0" class="mt-auto flex gap-1.5 pt-1">
          <button v-for="action in actions" :key="action.action" type="button" :aria-label="action.label" :aria-disabled="busy ? 'true' : undefined" :class="buttonClass" class="h-11 flex-1 rounded-[10px] px-2.5 @min-[640px]/times:h-8 @min-[640px]/times:flex-none @min-[640px]/times:rounded-lg" @click="action.act">{{ action.word }}</button>
        </div>
        <!-- 44 px to press, 12 of them in the card's own room at the bottom, so the words stand as far from its edge as
             in any card. -->
        <RouterLink v-if="flow.asleep !== null" :to="page" :aria-label="`${OPEN} ${called}`" class="-mb-3 mt-auto flex min-h-11 items-center self-start font-medium text-ink underline">{{ OPEN }}</RouterLink>
      </li>
    </ul>

    <ContextMenu
      v-if="menu !== null && menuRow !== null"
      :key="`${menu.key}:${menu.at.x}:${menu.at.y}`"
      :name="menuRow.menu"
      :items="menuRow.actions.map(({ action, word }) => menuItem(action, word, 0))"
      :at="menu.at"
      to-left
      :toggle="menu.opener"
      @choose="choose"
      @close="closeMenu"
    />
  </section>
</template>

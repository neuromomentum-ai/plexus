<script setup lang="ts">
import { computed, ref } from 'vue'
import ContextMenu from './ContextMenu.vue'
import LastRun from './LastRun.vue'
import ModePill from './ModePill.vue'
import WarningLine from './WarningLine.vue'
import { item as menuItem } from '../graph/menus'
import { noteParts } from '../listener'
import { focusOne, useRowMenu } from '../rowMenu'
import { keepsFocus } from '../rows'
import { actionsOf, dayWords, listensWords, menuName, openLabel, TRIGGERS, underWords } from '../triggers/page'
import type { FlowListener, TriggersFlow } from '../types'
import { listCellClass } from '../style'

// `queue`: the read's sentence of why this host cannot start a run; while it stands no button is filled.
const props = defineProps<{ flows: TriggersFlow[]; may: boolean; queue: string | null; busy?: boolean }>()
const emit = defineEmits<{ set: [slug: string, mode: FlowListener['mode']] }>()

function set(slug: string, mode: FlowListener['mode']): void {
  if (!props.busy) {
    emit('set', slug, mode)
  }
}

const items = computed(() =>
  props.flows.map((flow) => {
    const { slug, name, listener, last, day } = flow
    const listens = listensWords(listener)

    return {
      key: slug,
      name,
      page: `/flows/${slug}/versions`,
      mode: listener.mode,
      listens,
      // Its conditions and its window, with a dot between the two.
      facts: listens.line?.split(' · ') ?? [],
      note: listener.note === null ? null : noteParts(listener.note),
      fixed: listener.fixed,
      under: underWords(listener),
      last,
      // A line breaks between the two counts and within neither.
      day: dayWords(day)?.split(', ') ?? [],
      menu: menuName(name),
      actions: actionsOf(flow, props.may, props.queue).map(({ mode, word, label, filled }) => ({ action: mode, word, label, filled, act: () => set(slug, mode) })),
    }
  }),
)

const box = ref<HTMLElement | null>(null)
const { menu, menuRow, toggleMenu, closeMenu, choose } = useRowMenu(box, items, () => props.busy === true)

/** A trigger's row in the table and its card: the width shows one of the two. */
const rowsOf = (slug: string): HTMLElement[] => [...(box.value?.querySelectorAll<HTMLElement>('[data-trigger]') ?? [])].filter((row) => row.dataset.trigger === slug)

/** Gives the focus to the first button of a trigger's row, or to its link when it has none; false without a row. */
function focusTrigger(slug: string): boolean {
  return focusOne(rowsOf(slug).flatMap((row) => [...row.querySelectorAll<HTMLElement>(row.querySelector('button') === null ? 'a' : 'button')]))
}

/** Gives the focus to the flow's name in its row, which sends nothing; false without a row. */
const focusFlow = (slug: string, how?: FocusOptions): boolean => focusOne(rowsOf(slug).map((row) => row.querySelector('a')), how)

/** `holdsFocus`: whether the focus is on the list itself, on nothing in it. `isOpen`: whether a row's menu is open. */
defineExpose({ focusTrigger, focusFlow, focusList: (how?: FocusOptions) => focusOne([box.value], how), holdsFocus: () => document.activeElement === box.value, isOpen: computed(() => menuRow.value !== null) })

const head = 'whitespace-nowrap px-2 py-[7px] font-semibold'
// What is typed is shown sign by sign: the code face joins some pairs.
const sourceClass = 'font-mono text-[13px] font-semibold [font-variant-ligatures:none]'
const smallClass = 'block text-[13px] leading-[18px]'
const openClass = 'mt-0.5 inline-block whitespace-nowrap py-0.5 font-medium text-ink underline'
const buttonClass = (filled: boolean): string => (filled ? 'primary-action justify-center' : 'cursor-pointer border border-solid border-line-strong bg-surface font-medium text-ink')
</script>

<template>
  <section v-bind="keepsFocus" ref="box" aria-label="The triggers" class="@container/triggers min-w-0 rounded-xl">
    <!-- By the width of the list itself: a table, a row's buttons beside it where they fit and else behind "⋯";
         narrower, a card for each trigger with the same words in one order. A button is keyed by its mode: none
         turns into another under the focus. -->
    <div class="relative hidden rounded-xl border border-line bg-surface @min-[900px]/triggers:block">
      <table class="w-full border-collapse text-sm leading-5">
        <caption class="px-[18px] pb-2 pt-3.5 text-left text-base font-semibold leading-6">{{ TRIGGERS.caption }}</caption>
        <thead>
          <tr class="text-left text-[13px] leading-[18px] text-muted">
            <th scope="col" :class="head" class="pl-[18px]">{{ TRIGGERS.flow }}</th>
            <th scope="col" :class="head">{{ TRIGGERS.listens }}</th>
            <th scope="col" :class="head">{{ TRIGGERS.mode }}</th>
            <th scope="col" :class="head">{{ TRIGGERS.last }}</th>
            <th scope="col" :class="head">{{ TRIGGERS.day }}</th>
            <th scope="col" :class="head" class="pr-[18px]"><span class="sr-only">{{ TRIGGERS.actions }}</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="{ key, name, page, mode, listens, facts, note, fixed, under, last, day, menu: menuLabel, actions } in items" :key="key" :data-trigger="key" class="border-t border-line align-top">
            <td :class="listCellClass" class="min-w-[154px] pl-[18px]"><RouterLink :to="page" class="font-semibold text-ink underline [overflow-wrap:anywhere]">{{ name }}</RouterLink></td>
            <td :class="listCellClass" class="w-[27%] min-w-[216px] [overflow-wrap:anywhere]">
              <span class="text-muted">{{ listens.kind }}</span>{{ ' ' }}<code :class="sourceClass">{{ listens.source }}</code>{{ listens.events }}
              <span v-if="facts.length > 0" class="block text-muted"><template v-for="(fact, i) in facts" :key="i"><template v-if="i > 0">{{ ' ' }}<span class="mx-0.5">·</span>{{ ' ' }}</template>{{ fact }}</template></span>
              <WarningLine v-if="note !== null" :parts="note" small class="mt-1" />
              <RouterLink v-if="fixed" :to="page" :aria-label="openLabel(name)" :class="openClass">{{ TRIGGERS.open }}</RouterLink>
            </td>
            <td :class="listCellClass" class="w-[18%] min-w-[166px]">
              <ModePill :mode="mode" />
              <template v-if="under !== null">
                <span :class="[smallClass, mode === 'on' ? 'text-muted' : '']" class="mt-1">{{ under.before }}<b v-if="under.strong !== null" class="font-semibold">{{ under.strong }}</b>{{ under.words }}</span>
                <span v-if="under.since !== null" :class="smallClass" class="text-muted">{{ under.since }}</span>
              </template>
            </td>
            <td :class="listCellClass" class="min-w-[166px] @min-[1200px]/triggers:min-w-[200px]">
              <!-- The run and its status, and the rest of it under them however wide the column is. -->
              <span v-if="last !== null" class="flex flex-wrap items-center gap-x-2 gap-y-0.5 [&>:nth-child(n+3)]:basis-full">
                <LastRun :run="last" snug utc />
              </span>
              <span v-else class="text-muted">{{ TRIGGERS.noRun }}</span>
            </td>
            <td :class="listCellClass" class="min-w-[136px]">
              <template v-for="(part, i) in day" :key="i"><template v-if="i > 0">, </template><span class="whitespace-nowrap">{{ part }}</span></template>
              <span v-if="day.length === 0" class="text-muted">{{ TRIGGERS.none }}</span>
            </td>
            <td class="py-2 pl-2 pr-[18px] text-right">
              <span v-if="actions.length > 0" class="hidden justify-end gap-1.5 whitespace-nowrap @min-[1100px]/triggers:flex">
                <button v-for="action in actions" :key="action.action" type="button" :aria-label="action.label" :aria-disabled="busy ? 'true' : undefined" :class="buttonClass(action.filled)" class="h-8 rounded-lg px-2.5" @click="action.act">{{ action.word }}</button>
              </span>
              <button
                v-if="actions.length > 0"
                type="button"
                :aria-label="menuLabel"
                aria-haspopup="menu"
                :aria-expanded="menuRow?.key === key ? 'true' : 'false'"
                :aria-disabled="busy ? 'true' : undefined"
                :class="buttonClass(false)"
                class="h-8 w-8 rounded-lg px-0 @min-[1100px]/triggers:hidden"
                @click="toggleMenu(key, $event.currentTarget as HTMLElement)"
              >
                <span aria-hidden="true" class="text-lg leading-none">⋯</span>
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <ul role="list" :aria-label="TRIGGERS.caption" class="m-0 grid list-none grid-cols-1 gap-3.5 p-0 @min-[640px]/triggers:grid-cols-2 @min-[900px]/triggers:hidden">
      <li v-for="{ key, name, page, mode, listens, facts, note, fixed, under, last, day, actions } in items" :key="key" :data-trigger="key" class="flex min-w-0 flex-col gap-1.5 rounded-xl border border-line bg-surface px-4 py-3.5">
        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
          <RouterLink :to="page" class="min-w-0 font-semibold text-ink underline [overflow-wrap:anywhere]">{{ name }}</RouterLink>
          <ModePill :mode="mode" />
        </div>
        <div class="[overflow-wrap:anywhere]">
          <span class="text-muted">{{ listens.kind }}</span>{{ ' ' }}<code :class="sourceClass">{{ listens.source }}</code>{{ listens.events }}
          <span v-if="facts.length > 0" class="block text-muted"><template v-for="(fact, i) in facts" :key="i"><template v-if="i > 0">{{ ' ' }}<span class="mx-0.5">·</span>{{ ' ' }}</template>{{ fact }}</template></span>
          <WarningLine v-if="note !== null" :parts="note" small class="mt-1" />
          <RouterLink v-if="fixed" :to="page" :aria-label="openLabel(name)" :class="openClass">{{ TRIGGERS.open }}</RouterLink>
        </div>
        <div v-if="under !== null">
          <span :class="[smallClass, mode === 'on' ? 'text-muted' : '']">{{ under.before }}<b v-if="under.strong !== null" class="font-semibold">{{ under.strong }}</b>{{ under.words }}</span>
          <span v-if="under.since !== null" :class="smallClass" class="text-muted">{{ under.since }}</span>
        </div>
        <div class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
          <span class="text-muted">{{ TRIGGERS.last }}:</span>
          <!-- A run has a line of its own under its label, whatever the length of its words. -->
          <span v-if="last !== null" class="flex min-w-0 basis-full flex-wrap items-center gap-x-2 gap-y-0.5">
            <LastRun :run="last" snug utc />
          </span>
          <span v-else class="text-muted">{{ TRIGGERS.noRun }}</span>
        </div>
        <div class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
          <span class="text-muted">{{ TRIGGERS.day }}:</span>
          <span v-if="day.length > 0"><template v-for="(part, i) in day" :key="i"><template v-if="i > 0">, </template><span class="whitespace-nowrap">{{ part }}</span></template></span>
          <span v-else class="text-muted">{{ TRIGGERS.none }}</span>
        </div>
        <div v-if="actions.length > 0" class="mt-auto flex gap-2 pt-1 @min-[640px]/triggers:gap-1.5">
          <button v-for="action in actions" :key="action.action" type="button" :aria-label="action.label" :aria-disabled="busy ? 'true' : undefined" :class="buttonClass(action.filled)" class="h-11 flex-1 rounded-[10px] px-2.5 @min-[640px]/triggers:h-8 @min-[640px]/triggers:flex-none @min-[640px]/triggers:rounded-lg" @click="action.act">{{ action.word }}</button>
        </div>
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

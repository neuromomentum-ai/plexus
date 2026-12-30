<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue'
import CalledRunLine from './CalledRunLine.vue'
import ItemHead from './ItemHead.vue'
import WaitMark from './WaitMark.vue'
import { count, duration, elapsed, usd } from '../format'
import { focusFell } from '../navigation'
import { callsModel, usdCell } from '../runs/called'
import { failureReason, failureWords, shortReason, STOPPED } from '../runs/failures'
import { wentOnWords } from '../runs/goingOn'
import { grouped, type ItemGroup, opened, type RoutePart } from '../runs/items'
import { RUN_STATUS } from '../runs/names'
import { WAIT, waitedMs, waitOfStep } from '../runs/waits'
import { wrapClass } from '../style'
import type { RunDetail, RunStep } from '../types'

/**
 * The table of a run's route: a row for each step, with its failure under it, the steps of a loop's item under a head that
 * folds them, and a divider where the run went on. The page says which step is at work, which one waits and which one its
 * panel shows.
 */
const props = defineProps<{
  run: RunDetail
  selected: RunStep | null
  working: RunStep | null
  workingMs: number | null
  waitingStep: RunStep | null
}>()
const emit = defineEmits<{ choose: [sequence: number] }>()

const title = computed(() => {
  const { status, steps } = props.run

  return `The route, ${count(steps.length, 'step')}${status === RUN_STATUS.waiting || status === RUN_STATUS.running ? ' so far' : ''}`
})

/** Whether a person opened or closed an item, by the number of its first step. */
const pressed = reactive(new Map<number, boolean>())
const firstOf = (part: RoutePart): number => part.steps[0]!.sequence
const isOpen = (part: RoutePart): boolean => pressed.get(firstOf(part)) ?? opened(part, props.run, props.selected)

const parts = computed(() => grouped(props.run.steps))

// Another step chosen opens the item it stands in, closed by hand or not: it can be chosen on the map. The step shown that
// only follows the one at work leaves the item as the reader pressed it.
watch(
  () => props.selected?.sequence,
  (sequence) => {
    if (sequence === props.working?.sequence) {
      return
    }

    const its = parts.value.find((part) => part.steps.some((step) => step.sequence === sequence))

    if (its !== undefined && pressed.get(firstOf(its)) === false) {
      pressed.delete(firstOf(its))
    }
  },
)

type Line = { key: string } & ({ group: ItemGroup; open: boolean } | { step: RunStep } | { wentOn: string })

/** The dividers of the goings on after a step. */
const dividers = (step: RunStep): Line[] =>
  (props.run.halts ?? [])
    .filter((halt) => halt.after_step === step.sequence)
    .map((halt, at) => ({ key: `went-on-${step.sequence}-${at}`, wentOn: wentOnWords(halt.went_on_at) }))

/** The lines of a part: an item's head, then the steps with their dividers; of a closed item those after its last step. */
function linesOf(part: RoutePart): Line[] {
  const steps = part.steps.flatMap((step): Line[] => [{ key: `step-${step.sequence}`, step }, ...dividers(step)])

  if (part.item === null) {
    return steps
  }

  const open = isOpen(part)
  const head = { key: `item-${firstOf(part)}`, group: { ...part, item: part.item }, open }

  return [head, ...(open ? steps : dividers(part.steps.at(-1)!))]
}

const lines = computed(() => parts.value.flatMap(linesOf))

const table = ref<HTMLTableElement | null>(null)

/** The focus of a row that a read folds away goes to the head of its item. Each line is a body of the table, in order. */
watch(lines, async (_now, before) => {
  const line = before[[...(table.value?.tBodies ?? [])].findIndex((body) => body.contains(document.activeElement))]

  if (line === undefined || !('step' in line)) {
    return
  }

  await nextTick()

  const { sequence } = line.step
  const head = lines.value.findIndex((one) => 'group' in one && !one.open && one.group.steps.some((step) => step.sequence === sequence))

  if (head !== -1 && focusFell()) {
    table.value?.tBodies[head]?.querySelector('button')?.focus({ preventScroll: true })
  }
})

/** What the line under a failed step's row says: its failure, the reason, and the try that followed. */
function failedRow(step: RunStep): string {
  if (step.failure === STOPPED) {
    return `Failed: ${failureWords(step.failure)}`
  }

  const reason = shortReason(failureReason(step.error))
  const said = `Failed: ${failureWords(step.failure)}${reason === '' ? '' : `. ${reason}`}`
  const next = step.tried_again

  return next ? `${said}${/[.!?…]$/.test(said) ? '' : '.'} Tried again, try ${next.number} of ${next.of}.` : said
}

/** A step's time in words: how long it waited when it did, since its own time is then only the time played. */
function timeWords(step: RunStep): string {
  if (step === props.waitingStep) {
    return ''
  }

  const its = waitOfStep(props.run.waits ?? [], step.sequence)
  const waited = its === null ? null : waitedMs(its)

  return waited === null ? duration(step.duration_ms) : WAIT.waited(waited)
}

const last = computed(() => props.run.steps.at(-1))

/** The port a step left by; none of a step its loop skipped, which left by none. */
function leftBy(step: RunStep): string {
  if (step.skipped === true) {
    return ''
  }

  return step === last.value && step.type === 'output' ? 'ends the run' : (step.port ?? '')
}

const stepCost = (step: RunStep) => usdCell(step) ?? (step.cost_usd === null && !callsModel(step) ? '' : usd(step.cost_usd))

const cell = 'px-2 py-[7px] max-sm:px-1.5'
const firstCell = 'pl-[18px] max-sm:pl-3.5'
</script>

<template>
  <section aria-label="Steps of this run" tabindex="0" class="relative min-w-0 flex-[1_1_560px] overflow-x-auto rounded-xl border border-line bg-surface">
    <table ref="table" class="w-full border-collapse text-sm leading-5">
      <caption class="px-[18px] pb-2 pt-3.5 text-left text-base font-semibold leading-6 max-sm:px-3.5 max-sm:pb-1.5 max-sm:pt-3">{{ title }}</caption>
      <thead>
        <tr class="text-left text-[13px] text-muted">
          <th scope="col" :class="[cell, firstCell]" class="font-semibold">Step</th>
          <th scope="col" :class="cell" class="font-semibold">Node</th>
          <!-- The type and the cost are left out on a phone, where they would push the time out of sight:
               the step's panel says both. -->
          <th scope="col" :class="cell" class="font-semibold max-sm:hidden">Type</th>
          <th scope="col" :class="cell" class="font-semibold">Left by</th>
          <th scope="col" :class="cell" class="text-right font-semibold max-sm:pr-3.5">Time</th>
          <th scope="col" :class="cell" class="pr-[18px] text-right font-semibold max-sm:hidden">USD</th>
        </tr>
      </thead>
      <template v-for="line in lines" :key="line.key">
        <ItemHead
          v-if="'group' in line"
          :run="run"
          :group="line.group"
          :open="line.open"
          @press="pressed.set(firstOf(line.group), !line.open)"
        />
        <tbody v-else-if="'step' in line" class="border-t border-line">
          <tr
            :aria-current="line.step === waitingStep ? 'step' : undefined"
            :class="
              line.step !== selected
                ? ''
                : line.step === waitingStep
                  ? 'bg-wait-tint shadow-[inset_0_0_0_2px_var(--color-warn-ink)]'
                  : 'bg-fail-tint shadow-[inset_0_0_0_2px_var(--color-accent)]'
            "
          >
            <td :class="[cell, firstCell, line.step === waitingStep ? 'text-ink' : 'text-muted']">{{ line.step.sequence }}</td>
            <td :class="cell">
              <button
                type="button"
                :aria-pressed="line.step === selected"
                class="inline-flex max-w-full cursor-pointer items-center gap-2 border-0 bg-transparent p-0 text-left font-mono text-[13px] font-medium text-ink"
                @click="emit('choose', line.step.sequence)"
              >
                <svg v-if="callsModel(line.step)" aria-hidden="true" width="10" height="10" viewBox="0 0 10 10" class="flex-none">
                  <circle cx="5" cy="5" r="4.5" class="fill-accent" />
                </svg>
                <span class="break-words">{{ line.step.node_id }}</span>
                <span v-if="callsModel(line.step)" class="sr-only">, calls a model</span>
              </button>
              <CalledRunLine v-if="line.step.called" :run="line.step.called" />
            </td>
            <td :class="cell" class="text-muted max-sm:hidden">{{ line.step.type }}</td>
            <td :class="cell" class="break-words">
              <span v-if="line.step === working" class="inline-flex items-center gap-1.5 font-semibold text-accent">
                <svg aria-hidden="true" width="10" height="10" viewBox="0 0 10 10" class="plexus-at-work flex-none"><circle cx="5" cy="5" r="4" class="fill-accent" /></svg>
                Running
              </span>
              <span v-else-if="line.step === waitingStep" class="inline-flex items-center gap-1.5 font-semibold text-warn-ink"><WaitMark :size="12" />{{ WAIT.waitingMark }}</span>
              <span v-else :class="leftBy(line.step) === 'ends the run' ? 'text-muted' : ''">{{ leftBy(line.step) }}</span>
            </td>
            <td v-if="line.step === working" :class="cell" class="whitespace-nowrap text-right font-mono text-[13px] max-sm:pr-3.5">{{ workingMs === null ? '' : elapsed(workingMs) }}</td>
            <td v-else :class="cell" class="whitespace-nowrap text-right text-muted max-sm:pr-3.5">{{ timeWords(line.step) }}</td>
            <td :class="cell" class="whitespace-nowrap pr-[18px] text-right font-mono text-[13px] max-sm:hidden">{{ stepCost(line.step) }}</td>
          </tr>
          <tr v-if="line.step.failure" :class="line.step === selected ? 'bg-fail-tint' : ''">
            <td colspan="6" :class="[firstCell, wrapClass]" class="pb-[7px] pr-[18px] pt-0 text-fail-ink max-sm:pr-3.5">{{ failedRow(line.step) }}</td>
          </tr>
        </tbody>
        <!-- A divider is no step: it has nothing to choose, and no count takes it. -->
        <tbody v-else class="border-t border-line">
          <tr class="bg-ground">
            <td colspan="6" class="px-[18px] py-[7px] text-[13px] font-semibold text-muted max-sm:px-3.5">{{ line.wentOn }}</td>
          </tr>
        </tbody>
      </template>
    </table>
  </section>
</template>

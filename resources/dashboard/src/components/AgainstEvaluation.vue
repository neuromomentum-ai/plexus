<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { readCompared } from '../compare'
import { againstHeading, againstNotes, comparable, countedOverruled, legendOf, optionWords, withOf } from '../evaluations/against'
import { EVALUATION_STATUS } from '../evaluations/names'
import { useResource } from '../resource'
import type { EvaluationComparison, EvaluationDetail } from '../types'
import { subheadClass, headingClass } from '../style'
import ReadingMark from './ReadingMark.vue'

/**
 * The evaluation set beside the one before it, or one the reader chooses. Nothing changes on choosing: "Compare" keeps
 * the choice in the address (`?with=`), in place. What the address asks is the API's to refuse, and its sentence is said.
 */
const props = defineProps<{ evaluation: Pick<EvaluationDetail, 'id' | 'status' | 'against' | 'others'> }>()

const route = useRoute()
const router = useRouter()

const ended = computed(() => comparable(props.evaluation.status))
const choices = computed(() => props.evaluation.others.filter((other) => other.id !== props.evaluation.id))
const asked = computed(() => (ended.value ? withOf(route.query) : null))
const before = computed(() => props.evaluation.against)

/** The address asks for the one before: it is in hand, and nothing is read. */
const askedBefore = computed(() => asked.value === null || (before.value !== null && asked.value === String(before.value.with.id)))
const wellFormed = computed(() => asked.value !== null && /^\d{1,18}$/.test(asked.value))

const { data, state, message } = useResource<{ comparison: EvaluationComparison }>(() =>
  askedBefore.value || !wellFormed.value ? null : `evaluations/${props.evaluation.id}/compare/${asked.value}`,
)

/** The comparison shown: the one before, or the answer for what the address asks (never one for an earlier ask). */
const shown = computed<EvaluationComparison | null>(() => {
  if (!ended.value) {
    return null
  }

  if (askedBefore.value) {
    return before.value
  }

  const answer = data.value?.comparison ?? null

  return answer !== null && wellFormed.value && answer.with.id === Number(asked.value) ? answer : null
})

const missing = computed(() => `There is no evaluation ${asked.value ?? ''} to compare with.`)

/** What "Compare" answers when it has nothing to change: said until the choice or the address moves. */
const answered = ref<string | null>(null)

/** The panel's one status line: what is read, what was refused, or which evaluation this one is set beside. */
const line = computed((): { text: string; tone: 'heading' | 'muted' | 'refused'; reads?: boolean } => {
  if (answered.value !== null) {
    return { text: answered.value, tone: 'muted' }
  }

  if (shown.value !== null) {
    return { text: againstHeading(shown.value), tone: 'heading' }
  }

  if (askedBefore.value) {
    return { text: 'No evaluation of this flow had finished when this one began.', tone: 'muted' }
  }

  if (!wellFormed.value || state.value === 'missing') {
    return { text: missing.value, tone: 'refused' }
  }

  if (state.value === 'loading' || state.value === 'ready') {
    return { text: 'Reading…', tone: 'muted', reads: true }
  }

  if (state.value === 'forbidden') {
    return { text: 'You may not view this.', tone: 'refused' }
  }

  return { text: message.value ?? 'The dashboard could not read this. Reload the page.', tone: 'refused' }
})

const lists = computed(() => {
  const found = shown.value === null ? null : readCompared({ better: shown.value.better, worse: shown.value.worse })

  return found === null
    ? []
    : [
        { name: 'Better', lines: found.better },
        { name: 'Worse', lines: found.worse },
      ]
})

// The form shows what is compared, and only "Compare" changes the address.
const choice = ref<number | null>(null)

watch(
  [asked, before, choices],
  () => {
    const named = wellFormed.value ? choices.value.find((other) => other.id === Number(asked.value)) : undefined

    choice.value = named?.id ?? (askedBefore.value ? (before.value?.with.id ?? null) : null)
  },
  { immediate: true },
)

/** While the next comparison is read the panel keeps its height, so a page that ends under it does not move the reader. */
const panel = ref<HTMLElement | null>(null)
const held = ref(0)

watch([shown, line], ([found, now]) => {
  if (found !== null || now.tone === 'refused') {
    held.value = 0
  }
})

watch([choice, asked], () => {
  answered.value = null
})

function compare(): void {
  if (choice.value === null) {
    answered.value = 'Choose an evaluation to compare with.'

    return
  }

  if (choice.value === shown.value?.with.id) {
    answered.value = 'That is the evaluation shown.'

    return
  }

  held.value = panel.value?.offsetHeight ?? 0
  void router.push({ name: route.name ?? 'evaluation', params: route.params, query: { ...route.query, with: String(choice.value) } })
}

const ids = useId()

const tones = { heading: 'm-0 font-semibold break-words', muted: 'm-0 text-muted', refused: 'm-0 break-words text-fail-ink' }
</script>

<template>
  <section
    ref="panel"
    :aria-labelledby="`${ids}-heading`"
    :style="held > 0 ? { minHeight: `${held}px` } : undefined"
    class="flex flex-col gap-1.5 rounded-xl border border-line bg-surface px-[18px] pb-4 pt-3.5"
  >
    <h2 :id="`${ids}-heading`" :class="headingClass">Against another evaluation</h2>

    <p v-if="evaluation.status === EVALUATION_STATUS.running" class="m-0 text-muted">The comparison is made when the evaluation ends.</p>
    <p v-else-if="!ended" class="m-0 text-muted">An evaluation that has not ended as passed or failed cannot be compared.</p>
    <p v-else-if="choices.length === 0 && before === null && asked === null" class="m-0 text-muted">
      This is the flow's first finished evaluation: there is none to compare it with.
    </p>

    <template v-else>
      <form v-if="choices.length > 0" class="flex flex-wrap items-center gap-x-2.5 gap-y-2" @submit.prevent="compare">
        <label :for="`${ids}-with`" class="text-muted">Compare with</label>
        <select :id="`${ids}-with`" v-model="choice" class="h-8 min-w-0 max-w-full rounded-lg border border-line-strong bg-surface px-2 text-ink">
          <option v-if="choice === null" :value="null" disabled>Choose an evaluation</option>
          <option v-for="other in choices" :key="other.id" :value="other.id">{{ optionWords(other) }}</option>
        </select>
        <button type="submit" class="primary-action h-8 px-3.5">Compare</button>
      </form>

      <!-- One element for the panel's whole life, so a screen reader hears what "Compare" led to. -->
      <p role="status" :class="tones[line.tone]"><ReadingMark v-if="line.reads">{{ line.text }}</ReadingMark><template v-else>{{ line.text }}</template></p>

      <template v-if="shown !== null">
        <p v-if="shown.better.length > 0 || shown.worse.length > 0" class="m-0 text-muted">{{ legendOf(shown) }}</p>
        <p v-for="note in againstNotes(shown)" :key="note" class="m-0 text-warn-ink">{{ note }}</p>
        <!-- The lists count an overruled play as passed: said of each side that has one, as read with the lists. -->
        <p v-for="line in countedOverruled([{ id: shown.with.id, overruled: shown.with.overruled }, { id: evaluation.id, overruled: shown.overruled }])" :key="line" class="m-0 text-muted">
          {{ line }}
        </p>
        <p v-if="shown.better.length === 0 && shown.worse.length === 0" class="m-0 text-muted">No case moved.</p>
        <div v-for="list in lists" :key="list.name">
          <template v-if="list.lines.length > 0">
            <h3 :class="subheadClass">{{ list.name }}</h3>
            <ul class="m-0 list-none p-0">
              <li v-for="one in list.lines" :key="one.id" class="break-words">
                <span class="break-all font-mono text-[13px]">{{ one.id }}</span>: {{ one.before }} → {{ one.after }}
              </li>
            </ul>
          </template>
        </div>
      </template>
    </template>
  </section>
</template>

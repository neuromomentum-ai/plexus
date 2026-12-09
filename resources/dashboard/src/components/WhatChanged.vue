<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { shortHash } from '../format'
import { typeWords } from '../graph/shape'
import { useResource } from '../resource'
import type { Comparison, DocumentEntry, SettingChange, VersionSummary } from '../types'
import { componentLine, documentLine, formStatus, mapLine, marked, pair, removedLine, settingCount, settingName, settingNote, skillLine, summary } from '../versions/changes'
import GraphMap from './GraphMap.vue'
import PageState from './PageState.vue'
import SettingValue from './SettingValue.vue'
import VersionHash from './VersionHash.vue'

/** `scrolls`: the panel scrolls on its own (on a wide screen), so it is a tab stop a keyboard can scroll it by. */
const props = defineProps<{ slug: string; versions: VersionSummary[]; scrolls: boolean }>()

const route = useRoute()
const router = useRouter()

// Leaving for a version's canvas changes the query too; the pair in hand is kept, so nothing is read again for that.
let lastQuery: Record<string, unknown> = {}
const query = computed(() => {
  if (route.name === 'versions') {
    lastQuery = route.query
  }

  return lastQuery
})

const shown = computed(() => pair(props.versions, query.value))

const { data, state, message } = useResource<{ comparison: Comparison }>(() =>
  shown.value === null ? null : `versions/${shown.value.to.id}/compare/${shown.value.from.id}`,
)

/** The comparison of the pair in use; one answered for another pair, while the next is read, is not shown. */
const comparison = computed(() => {
  const answer = data.value?.comparison ?? null

  return answer !== null && shown.value !== null && answer.from.id === shown.value.from.id && answer.to.id === shown.value.to.id ? answer : null
})

// The form shows the pair in use, and only "Compare" changes the address.
const from = ref<number | null>(null)
const to = ref<number | null>(null)
const status = ref('')

watch(
  shown,
  (now) => {
    from.value = now?.from.number ?? null
    to.value = now?.to.number ?? null
    status.value = ''
  },
  { immediate: true },
)

/**
 * While the next pair is read the panel shows no comparison, and would be short: a reader who pressed "Compare" far
 * down the page would be left where the shorter page ends. It keeps the height it had until the answer is there.
 */
const panel = ref<HTMLElement | null>(null)
const held = ref(0)

watch([comparison, state], ([found, now]) => {
  if (found !== null || now === 'failed' || now === 'forbidden' || now === 'missing') {
    held.value = 0
  }
})

/** A version in the From and To lists: its number, and the start of its hash. */
const optionWords = (version: { number: number; hash: string | null }): string => `Version ${version.number}${shortHash(version.hash) === '' ? '' : ` (${shortHash(version.hash)})`}`
const newestFirst = computed(() => [...props.versions].sort((a, b) => b.number - a.number))

function compare(): void {
  if (from.value === null || to.value === null) {
    return
  }

  if (from.value === to.value) {
    status.value = 'Choose two different versions.'

    return
  }

  status.value = ''
  held.value = panel.value?.offsetHeight ?? 0
  void router.push({ name: 'versions', params: { slug: props.slug }, query: { from: String(from.value), to: String(to.value) } })
}

const sentences = computed(() => (comparison.value === null ? [] : summary(comparison.value)))
/** What the form's status line says, and whether the eye reads it elsewhere already. */
const announced = computed(() => formStatus(status.value, state.value, sentences.value))
const lit = computed(() => (comparison.value === null ? null : marked(comparison.value)))
/** The map is shown when the graphs differ; a difference of documents or components alone has nothing to mark on it. */
const onTheMap = computed(() => {
  const found = comparison.value

  return found !== null && found.nodes.added.length + found.nodes.removed.length + found.nodes.changed.length + found.edges.added.length + found.edges.removed.length > 0
})

const documents = computed((): { entry: DocumentEntry; how: 'added' | 'removed' | 'changed' }[] => {
  const knowledge = comparison.value?.knowledge

  if (knowledge === undefined) {
    return []
  }

  return [
    ...knowledge.changed.map((entry) => ({ entry, how: 'changed' as const })),
    ...knowledge.added.map((entry) => ({ entry, how: 'added' as const })),
    ...knowledge.removed.map((entry) => ({ entry, how: 'removed' as const })),
  ]
})

/** The skills whose held copies differ; none while no comparison is in hand. */
const skillChanges = computed(() => (comparison.value === null ? [] : comparison.value.skills))

/** Two values the API told apart that look alike here (1 and 1.0 once parsed, the text "1" and the number 1): the row says why, under both. */
const note = (setting: SettingChange) => (comparison.value === null ? null : settingNote(setting, comparison.value.from.number, comparison.value.to.number))

function openCanvas(number: number): void {
  void router.push({ name: 'canvas', params: { slug: props.slug, number: String(number) } })
}

const ids = useId()

const label = 'm-0 text-[13px] font-semibold leading-[18px] text-muted'
const control = 'h-8 rounded-lg border border-line-strong bg-surface px-2 text-ink'
const list = 'm-0 flex list-none flex-col gap-1 p-0'
const cell = 'px-3.5 py-2 align-top'
</script>

<template>
  <section
    ref="panel"
    :aria-labelledby="`${ids}-heading`"
    :style="comparison === null && held > 0 ? { minHeight: `${held}px` } : undefined"
    :tabindex="scrolls ? 0 : undefined"
    class="flex min-w-0 flex-col gap-4 rounded-xl border border-line bg-surface px-5 pb-5 pt-[18px]"
  >
    <div class="flex flex-wrap items-center gap-x-4 gap-y-2.5">
      <h2 :id="`${ids}-heading`" class="m-0 text-[17px] font-bold leading-6">What changed</h2>
      <form v-if="shown !== null" class="ml-auto flex flex-wrap items-center gap-x-2.5 gap-y-2" @submit.prevent="compare">
        <label :for="`${ids}-from`" class="text-muted">From</label>
        <select :id="`${ids}-from`" v-model="from" :class="control">
          <option v-for="version in newestFirst" :key="version.id" :value="version.number">{{ optionWords(version) }}</option>
        </select>
        <label :for="`${ids}-to`" class="text-muted">To</label>
        <select :id="`${ids}-to`" v-model="to" :class="control">
          <option v-for="version in newestFirst" :key="version.id" :value="version.number">{{ optionWords(version) }}</option>
        </select>
        <button type="submit" class="primary-action h-8 px-3.5">Compare</button>
      </form>
    </div>
    <!-- The form's own status line, one element for its whole life, so a screen reader hears its words change. It is
         hidden while it repeats what the panel shows, so the eye never reads the summary's first sentence twice. -->
    <p v-if="shown !== null" role="status" :class="announced.hidden ? 'sr-only' : 'm-0 text-fail-ink'">{{ announced.text }}</p>

    <p v-if="shown === null" class="m-0">This flow has one version: there is nothing to compare it with.</p>

    <PageState v-else :state="state" :message="message">
      <template v-if="comparison !== null">
        <div class="flex flex-col gap-1 text-[15px] leading-[22px]">
          <p v-for="(sentence, i) in sentences" :key="i" class="m-0 max-w-[80ch]">{{ sentence }}</p>
        </div>

        <div v-if="comparison.nodes.changed.length > 0" class="flex flex-col gap-2">
          <h3 :class="label">Nodes changed</h3>
          <div v-for="node in comparison.nodes.changed" :key="node.id" class="overflow-hidden rounded-[10px] border border-line">
            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 border-b border-line bg-ground px-3.5 py-2.5">
              <svg aria-hidden="true" width="16" height="16" viewBox="0 0 18 18" class="flex-none"><circle cx="9" cy="9" r="6" class="fill-accent" /></svg>
              <span class="break-all font-mono text-[13px] font-medium">{{ node.id }}</span>
              <span class="text-muted">{{ typeWords(node.type) }}</span>
              <span v-if="node.type_was !== null" class="text-muted">was {{ typeWords(node.type_was) }}</span>
              <span class="ml-auto text-muted">{{ settingCount(node.settings.length) }}</span>
            </div>
            <!-- Never narrower than its three columns can be read at: on a phone it scrolls sideways inside its own region. -->
            <div v-if="node.settings.length > 0" role="region" :aria-label="`Settings of ${node.id}`" tabindex="0" class="overflow-x-auto">
              <table class="w-full min-w-[560px] table-fixed border-collapse">
                <caption class="sr-only">Settings of {{ node.id }}</caption>
                <colgroup>
                  <col class="w-[24%]" />
                  <col class="w-[38%]" />
                  <col class="w-[38%]" />
                </colgroup>
                <thead>
                  <tr class="text-left text-[13px] text-muted">
                    <th scope="col" :class="cell" class="font-semibold">Setting</th>
                    <th scope="col" :class="cell" class="font-semibold">Version {{ comparison.from.number }} <VersionHash :hash="comparison.from.hash" /></th>
                    <th scope="col" :class="cell" class="font-semibold">Version {{ comparison.to.number }} <VersionHash :hash="comparison.to.hash" /></th>
                  </tr>
                </thead>
                <tbody>
                  <template v-for="(setting, i) in node.settings" :key="i">
                    <tr class="border-t border-line">
                      <th
                        scope="row"
                        :rowspan="note(setting) !== null ? 2 : undefined"
                        :class="cell"
                        class="break-words text-left font-mono text-[13px] font-medium"
                      >{{ settingName(setting.path) }}</th>
                      <td :class="cell" class="min-w-0 break-words">
                        <SettingValue
                          :value="setting.was"
                          :set="setting.was_set"
                          :label="`${settingName(setting.path)} of ${node.id}, version ${comparison.from.number}`"
                          tone="was"
                        />
                      </td>
                      <td :class="cell" class="min-w-0 break-words">
                        <SettingValue
                          :value="setting.now"
                          :set="setting.now_set"
                          :label="`${settingName(setting.path)} of ${node.id}, version ${comparison.to.number}`"
                          tone="now"
                        />
                      </td>
                    </tr>
                    <tr v-if="note(setting) !== null">
                      <td colspan="2" class="px-3.5 pb-2 text-muted">{{ note(setting) }}</td>
                    </tr>
                  </template>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <div v-if="comparison.nodes.added.length > 0" class="flex flex-col gap-1.5">
          <h3 :class="label">Nodes added</h3>
          <ul role="list" :class="list">
            <li v-for="node in comparison.nodes.added" :key="node.id" class="flex flex-wrap items-baseline gap-x-2">
              <span class="break-all font-mono text-[13px] font-medium">{{ node.id }}</span>
              <span class="text-muted">{{ typeWords(node.type) }}</span>
            </li>
          </ul>
        </div>

        <div v-if="comparison.nodes.removed.length > 0" class="flex flex-col gap-1.5">
          <h3 :class="label">Nodes removed</h3>
          <ul role="list" :class="list">
            <li v-for="node in comparison.nodes.removed" :key="node.id" class="flex flex-wrap items-baseline gap-x-2">
              <span class="break-all font-mono text-[13px] font-medium">{{ node.id }}</span>
              <span class="text-muted">{{ typeWords(node.type) }}</span>
            </li>
          </ul>
        </div>

        <template v-for="side in (['added', 'removed'] as const)" :key="side">
          <div v-if="comparison.edges[side].length > 0" class="flex flex-col gap-1.5">
            <h3 :class="label">{{ side === 'added' ? 'Connections added' : 'Connections removed' }}</h3>
            <ul role="list" :class="list">
              <li v-for="(edge, i) in comparison.edges[side]" :key="i" class="break-words">
                <span class="break-all font-mono text-[13px]">{{ edge.from }}</span>:
                <span class="break-all font-mono text-[13px]">{{ edge.port }}</span> leads to
                <span class="break-all font-mono text-[13px]">{{ edge.to }}</span>
              </li>
            </ul>
          </div>
        </template>

        <div v-if="documents.length > 0" class="flex flex-col gap-1.5">
          <h3 :class="label">Documents</h3>
          <ul role="list" :class="list">
            <li v-for="(one, i) in documents" :key="i" class="break-words">{{ documentLine(one.entry, one.how) }}</li>
          </ul>
        </div>

        <!-- Each skill whose held copy differs, a line each; a changed text is shown as a changed prompt is, both sides. -->
        <div v-if="skillChanges.length > 0" class="flex flex-col gap-1.5">
          <h3 :id="`${ids}-skills`" :class="label">Skills</h3>
          <ul role="list" :aria-labelledby="`${ids}-skills`" class="m-0 flex list-none flex-col gap-2 p-0">
            <li v-for="skill in skillChanges" :key="skill.name" class="flex min-w-0 flex-col gap-2">
              <p class="m-0 break-words">{{ skillLine(skill) }}</p>
              <div v-if="skill.before !== null && skill.after !== null" class="overflow-hidden rounded-[10px] border border-line">
                <!-- Never narrower than its two columns can be read at: on a phone it scrolls sideways inside its own region. -->
                <div role="region" :aria-label="`Instructions of ${skill.name}`" tabindex="0" class="overflow-x-auto">
                  <table class="w-full min-w-[420px] table-fixed border-collapse">
                    <caption class="sr-only">Instructions of {{ skill.name }}</caption>
                    <thead>
                      <tr class="text-left text-[13px] text-muted">
                        <th scope="col" :class="cell" class="font-semibold">Version {{ comparison.from.number }} <VersionHash :hash="comparison.from.hash" /></th>
                        <th scope="col" :class="cell" class="font-semibold">Version {{ comparison.to.number }} <VersionHash :hash="comparison.to.hash" /></th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr class="border-t border-line">
                        <td :class="cell" class="min-w-0 break-words">
                          <SettingValue :value="skill.before" :set="true" :label="`Instructions of ${skill.name}, version ${comparison.from.number}`" tone="was" />
                        </td>
                        <td :class="cell" class="min-w-0 break-words">
                          <SettingValue :value="skill.after" :set="true" :label="`Instructions of ${skill.name}, version ${comparison.to.number}`" tone="now" />
                        </td>
                      </tr>
                    </tbody>
                  </table>
                </div>
              </div>
            </li>
          </ul>
        </div>

        <div v-if="comparison.components.length > 0" class="flex flex-col gap-1.5">
          <h3 :class="label">Components of this application</h3>
          <ul role="list" :class="list">
            <li v-for="component in comparison.components" :key="component.name" class="break-words">
              {{ componentLine(component, comparison.from.number, comparison.to.number) }}
            </li>
          </ul>
        </div>

        <div v-if="onTheMap" class="flex flex-col gap-2">
          <h3 :class="label">Where it sits in the flow</h3>
          <GraphMap :key="comparison.to.id" :version-id="comparison.to.id" :lit="lit" :chosen="[]" @select="openCanvas(comparison.to.number)" />
          <p class="m-0 text-muted">Marked: the nodes that changed or were added, and the connections added.</p>
          <p class="m-0 text-muted">{{ mapLine(comparison.to.number) }}</p>
          <p v-if="comparison.nodes.removed.length > 0" class="m-0 text-muted">{{ removedLine(comparison.nodes.removed.length) }}</p>
        </div>

        <p class="m-0 rounded-lg bg-ground px-3.5 py-3 text-muted">
          Moving nodes on the canvas is not a change: the layout is kept beside the version and needs no new evaluation.
        </p>
      </template>
    </PageState>
  </section>
</template>

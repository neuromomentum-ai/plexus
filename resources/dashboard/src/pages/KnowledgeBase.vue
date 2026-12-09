<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ApiError, put, UnreadAnswer } from '../api'
import DeleteKnowledge from '../components/DeleteKnowledge.vue'
import PageState from '../components/PageState.vue'
import StateBadge from '../components/StateBadge.vue'
import VersionHash from '../components/VersionHash.vue'
import UploadFiles from '../components/UploadFiles.vue'
import { size } from '../format'
import { BASE_PAGE, holderWords, NO_DESCRIPTION, NO_DOCUMENT, sentWords, UNKNOWN_BASE } from '../knowledge/library'
import {
  addedSentence,
  deletedSentence,
  deleteStamp,
  DOCUMENT,
  moved,
  movedSentence,
  named,
  ORDER,
  orderBody,
  orderFailure,
  orderOutcome,
  UPLOAD,
  useSay,
  WRITE,
  type DeleteTarget,
} from '../knowledge/write'
import { useResource } from '../resource'
import { holderName, savedLine } from '../skills/words'
import { announceSkill, takeSkillAnnouncement } from '../skills/write'
import type { BaseAnswer, BaseHolder } from '../types'

const props = defineProps<{ name: string }>()

const { data, state, reload } = useResource<BaseAnswer>(() => `knowledge/${encodeURIComponent(props.name)}`)

const base = computed(() => data.value?.base ?? null)
const canEdit = computed(() => state.value === 'ready' && data.value?.can?.edit === true)

// What the save that led here says, heard once on the page's status line when the base has been read.
const said = ref<string | null>(null)
const say = useSay(said)
// The order saves at each press: a move in flight, and what is said over the list of one that did not go through.
const moving = ref(false)
const orderAlert = ref<string | null>(null)
watch(
  () => props.name,
  (name) => {
    say(takeSkillAnnouncement(`base:${name}`))
    orderAlert.value = null
  },
  { immediate: true },
)

const router = useRouter()
const deleting = ref<InstanceType<typeof DeleteKnowledge> | null>(null)
const uploading = ref<InstanceType<typeof UploadFiles> | null>(null)
const documentsHeading = ref<HTMLElement | null>(null)
const list = ref<HTMLElement | null>(null)

/**
 * A deleted base has no page: the library says so, with the focus on its heading. A deleted document leaves the base, which
 * the page reads again quietly (a write's answer carries no base); the heading "Documents" takes the focus, as the button
 * that opened the dialog is gone.
 */
async function deleted(target: DeleteTarget): Promise<void> {
  if (target.kind === 'base') {
    announceSkill('knowledge', deletedSentence(target.name))
    await router.push({ name: 'knowledge' })

    return
  }

  orderAlert.value = null
  await reload(true)
  say(deletedSentence(target.name))
  await nextTick()
  documentsHeading.value?.focus()
}

/** After a delete refused as stale: the base as it is now, read quietly, so the page and its stamps are those of now. */
async function reread(): Promise<void> {
  orderAlert.value = null
  say(null)
  await reload(true)
  await nextTick()

  // The row of a delete that was made, and its button, are gone: when nothing holds the focus, the heading takes it.
  const held = document.activeElement

  if (held === null || held === document.body || !held.isConnected) {
    documentsHeading.value?.focus()
  }
}

/** Files added: the page reads the base again quietly, and says how many. */
async function added(count: number): Promise<void> {
  orderAlert.value = null
  await reload(true)
  say(addedSentence(count))
}

async function move(id: number, by: -1 | 1): Promise<void> {
  const current = base.value

  if (current === null || moving.value) {
    return
  }

  const next = moved(
    current.contents.map((document) => document.id),
    id,
    by,
  )
  const document = current.contents.find((one) => one.id === id)

  if (next === null || document === undefined) {
    return
  }

  moving.value = true
  orderAlert.value = null

  // The controls stay inert until the base is read again: before that read the page holds the old order and its old stamp.
  try {
    let outcome: ReturnType<typeof orderOutcome>
    let status = 200

    try {
      outcome = orderOutcome(200, await put(`knowledge/${encodeURIComponent(current.name)}/order`, orderBody(next, current.stamp, current.id)))
    } catch (error) {
      status = error instanceof ApiError || error instanceof UnreadAnswer ? error.status : 0
      outcome = orderFailure(error)
    }

    orderAlert.value = outcome.alert

    if (outcome.moved) {
      await reload(true)
      say(movedSentence(document.name, next.indexOf(id) + 1, next.length))
    } else if (outcome.reread) {
      say(null)
      // A base that is gone is read as missing, so the page says it; a stale order is read again quietly, under its alert.
      await reload(status !== 404)
    }
  } finally {
    moving.value = false
  }

  // A list that is reordered moves its nodes, which loses the focus: the button pressed is where the reader was.
  await nextTick()
  list.value?.querySelector<HTMLElement>(`[data-move="${id}-${by === -1 ? 'up' : 'down'}"]`)?.focus()
}
const saved = computed(() => (base.value === null ? null : savedLine(base.value.saved_at, base.value.author)))
const canvasOf = (version: BaseHolder) => ({ name: 'canvas', params: { slug: version.flow.slug, number: String(version.number) } })

const section = 'flex min-w-0 flex-col rounded-xl border border-line bg-surface'
const sectionHead = 'flex flex-col gap-1 border-b border-line px-6 py-4'
</script>

<template>
  <!-- The ways into writing stand at the head's right, as K2 has them, within the page's measure; under it when narrow. -->
  <div class="flex w-full max-w-[1120px] flex-wrap items-start gap-x-6 gap-y-3">
    <div class="flex min-w-0 flex-[1_1_420px] flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex flex-wrap items-center gap-x-2 gap-y-1 text-muted">
        <RouterLink to="/knowledge" class="text-muted no-underline">Knowledge</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <span aria-current="page" class="min-w-0 font-semibold text-ink [overflow-wrap:anywhere]">{{ name }}</span>
      </nav>
      <h1 class="m-0 min-w-0 font-mono text-2xl font-medium leading-8 [overflow-wrap:anywhere]">{{ name }}</h1>
      <!-- Only what was read for this name: while the next base is read, the former one's head is not left under it. -->
      <template v-if="base && state === 'ready'">
        <p v-if="base.description !== null" class="m-0 max-w-[70ch] whitespace-pre-line [overflow-wrap:anywhere]">{{ base.description }}</p>
        <p v-else class="m-0 text-muted">{{ NO_DESCRIPTION }}</p>
        <p v-if="saved" class="m-0 text-muted [overflow-wrap:anywhere]">{{ saved }}</p>
      </template>
    </div>
    <div v-if="base && canEdit" class="flex flex-wrap items-center gap-2">
      <RouterLink :to="{ name: 'knowledge-edit', params: { name } }" class="primary-action h-9 px-3.5 font-semibold">{{ WRITE.edit }}</RouterLink>
      <button
        type="button"
        class="h-9 cursor-pointer rounded-lg border border-solid border-fail bg-surface px-3.5 font-medium text-fail-ink"
        @click="deleting?.open({ kind: 'base', name: base.name, documents: base.contents.length, versions: base.versions.length, stamp: deleteStamp(base), baseId: base.id })"
      >
        {{ WRITE.delete }}
      </button>
    </div>
  </div>
  <DeleteKnowledge v-if="canEdit" ref="deleting" @deleted="deleted" @reread="reread" />
  <UploadFiles v-if="canEdit" ref="uploading" @added="added" />

  <PageState :state="state" :missing="UNKNOWN_BASE" :done="said">
    <div v-if="base" class="flex w-full max-w-[1120px] flex-col gap-5">
      <section aria-labelledby="base-documents" :class="section">
        <!-- The ways into adding stand at the heading's right, as K2 has them; under it when narrow. -->
        <div class="flex flex-wrap items-start gap-x-4 gap-y-3 border-b border-line px-6 py-4">
          <div class="flex min-w-0 flex-[1_1_320px] flex-col gap-1">
            <!-- Out of the tab order, and where the focus goes when the button that was pressed is gone with its document. -->
            <h2 id="base-documents" ref="documentsHeading" tabindex="-1" class="m-0 text-base font-bold leading-6">{{ BASE_PAGE.documents }}</h2>
            <p v-if="base.contents.length === 0" class="m-0 flex items-start gap-2 text-warn-ink">
              <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]">
                <path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" />
              </svg>
              <span class="min-w-0 [overflow-wrap:anywhere]">{{ NO_DOCUMENT }}</span>
            </p>
            <p v-else class="m-0 text-muted">{{ sentWords(base.documents, base.bytes) }}</p>
          </div>
          <div v-if="canEdit" class="flex flex-wrap items-center gap-2">
            <RouterLink
              :to="{ name: 'knowledge-document-new', params: { name: base.name } }"
              class="flex h-9 flex-none items-center rounded-lg border border-solid border-accent bg-accent px-3.5 font-semibold text-surface no-underline"
            >
              {{ DOCUMENT.add }}
            </RouterLink>
            <button
              type="button"
              class="primary-action h-9 px-3.5 font-semibold"
              @click="uploading?.open({ name: base.name, held: base.contents.map((document) => document.name) })"
            >
              {{ UPLOAD.open }}
            </button>
          </div>
        </div>
        <p v-if="orderAlert !== null" role="alert" class="m-0 border-b border-line px-6 py-3 text-fail-ink [overflow-wrap:anywhere]">{{ orderAlert }}</p>
        <ol v-if="base.contents.length > 0" ref="list" role="list" class="m-0 list-none p-0">
          <li v-for="(document, at) in base.contents" :key="document.id" class="flex min-w-0 flex-col gap-2 border-b border-line px-6 py-3 last:border-b-0 max-sm:px-4">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
              <span class="w-5 flex-none text-muted">{{ at + 1 }}</span>
              <h3 class="m-0 min-w-0 flex-[1_1_200px] font-mono text-sm font-medium leading-[22px] [overflow-wrap:anywhere]">{{ document.name }}</h3>
              <span class="flex-none text-muted">{{ size(document.bytes) }}</span>
              <!-- Named by its visible word first, then by the document: "Edit Opening hours.md". The address holds the id alone. -->
              <div v-if="canEdit" class="flex min-w-0 flex-wrap items-center gap-2 max-sm:basis-full">
                <button
                  type="button"
                  :data-move="`${document.id}-up`"
                  :aria-label="named(ORDER.up, document.name)"
                  :aria-disabled="moving || at === 0 ? 'true' : undefined"
                  class="h-8 rounded-lg border border-solid border-line-strong px-2.5 font-medium max-sm:px-2"
                  :class="moving || at === 0 ? 'cursor-not-allowed bg-badge text-muted' : 'cursor-pointer bg-surface text-ink'"
                  @click="move(document.id, -1)"
                >
                  {{ ORDER.up }}
                </button>
                <button
                  type="button"
                  :data-move="`${document.id}-down`"
                  :aria-label="named(ORDER.down, document.name)"
                  :aria-disabled="moving || at === base.contents.length - 1 ? 'true' : undefined"
                  class="h-8 rounded-lg border border-solid border-line-strong px-2.5 font-medium max-sm:px-2"
                  :class="moving || at === base.contents.length - 1 ? 'cursor-not-allowed bg-badge text-muted' : 'cursor-pointer bg-surface text-ink'"
                  @click="move(document.id, 1)"
                >
                  {{ ORDER.down }}
                </button>
                <RouterLink
                  :to="{ name: 'knowledge-document-edit', params: { name: base.name, id: String(document.id) } }"
                  :aria-label="named(DOCUMENT.edit, document.name)"
                  class="primary-action h-8 px-2.5 max-sm:px-2"
                >
                  {{ DOCUMENT.edit }}
                </RouterLink>
                <button
                  type="button"
                  :aria-label="named(WRITE.delete, document.name)"
                  class="h-8 cursor-pointer rounded-lg border border-solid border-fail bg-surface px-2.5 font-medium text-fail-ink max-sm:px-2"
                  @click="deleting?.open({ kind: 'document', name: document.name, base: base.name, id: document.id, stamp: document.stamp })"
                >
                  {{ WRITE.delete }}
                </button>
              </div>
            </div>
            <!-- Closed on arrival, its text read as text, never as markup: the line breaks kept, a long word broken where it must be. -->
            <details class="pl-8">
              <summary class="cursor-pointer text-muted">{{ BASE_PAGE.text }}<span class="sr-only"> of {{ document.name }}</span></summary>
              <pre class="m-0 mt-2 max-w-[80ch] whitespace-pre-wrap font-mono text-[13px] leading-5 [overflow-wrap:anywhere]">{{ document.text }}</pre>
            </details>
          </li>
        </ol>
      </section>

      <section aria-labelledby="base-held" :class="section">
        <div :class="sectionHead">
          <h2 id="base-held" class="m-0 text-base font-bold leading-6">{{ BASE_PAGE.holders }}</h2>
          <p class="m-0 text-muted">{{ BASE_PAGE.holdersLead }}</p>
        </div>
        <p v-if="base.versions.length === 0" class="m-0 px-6 py-3 text-muted">{{ BASE_PAGE.noHolder }}</p>
        <ul v-else role="list" class="m-0 list-none p-0">
          <li v-for="version in base.versions" :key="version.id" class="flex flex-wrap items-center gap-x-3 gap-y-1.5 border-b border-line px-6 py-3 last:border-b-0">
            <RouterLink :to="canvasOf(version)" class="min-w-0 font-semibold text-ink no-underline hover:text-accent [overflow-wrap:anywhere]">
              {{ holderName(version) }}
            </RouterLink>
            <VersionHash :hash="version.hash ?? null" />
            <StateBadge :state="version.state" />
            <span class="min-w-0 flex-[1_1_200px]" :class="holderWords(version).warn ? 'text-warn-ink' : 'text-muted'">{{ holderWords(version).text }}</span>
          </li>
        </ul>
      </section>
    </div>
  </PageState>
</template>

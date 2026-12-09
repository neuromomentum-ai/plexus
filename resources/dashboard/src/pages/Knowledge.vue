<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import DeleteKnowledge from '../components/DeleteKnowledge.vue'
import PageState from '../components/PageState.vue'
import RenameKnowledge from '../components/RenameKnowledge.vue'
import { basePageRoute, documentsWords, EMPTY_LIBRARY, heldByWords, LIBRARY_LEAD, NO_DESCRIPTION, NO_DOCUMENT, SOURCES_NOTE } from '../knowledge/library'
import { deletedSentence, hasPage, RENAME, useSay, WRITE, type DeleteTarget } from '../knowledge/write'
import { useResource } from '../resource'
import { savedWords } from '../skills/words'
import { takeSkillAnnouncement } from '../skills/write'
import type { KnowledgeAnswer, LibraryBase } from '../types'

const { data, state, reload } = useResource<KnowledgeAnswer>(() => 'knowledge')

/** One term of a base's card: its heading, what it says, and whether it is said in the muted ink. */
interface Term {
  term: string
  value: string
  quiet: boolean
}

/**
 * What a card says under its heading. A base nobody holds that has no document is the library's own news and not a
 * thing held, so it says no "Held by", as a skill that cannot be used says what of it could be read.
 */
function termsOf(base: LibraryBase): Term[] {
  const terms: Term[] = [{ term: 'Documents', value: documentsWords(base.documents, base.bytes), quiet: base.documents === 0 }]

  if (base.documents > 0 || base.held.versions > 0) {
    terms.push({ term: 'Held by', value: heldByWords(base.held), quiet: base.held.versions === 0 })
  }

  const saved = savedWords(base.saved_at, base.author)

  if (saved !== null) {
    terms.push({ term: 'Saved', value: saved, quiet: false })
  }

  return terms
}

/** A card links only a base whose name the library can be asked for and that has a page: `new` is the form's address. */
const opens = (base: LibraryBase) => base.openable && hasPage(base.name)

const rows = computed(() => (data.value?.bases ?? []).map((base) => ({ base, terms: termsOf(base), opens: opens(base) })))
const canEdit = computed(() => data.value?.can?.edit === true)

/** A base with no page that the reader may rename or delete here: its stored name breaks the rule, so it has no page to do either on. */
const mendable = (base: LibraryBase) => !base.openable && canEdit.value && hasPage(base.name)

// What the page says on its status line: what a delete said, heard once when the library has been read (a base deleted on
// its own page, which led here), and what a rename or a delete here did.
const said = ref<string | null>(null)
const say = useSay(said)

say(takeSkillAnnouncement('knowledge'))

const renaming = ref<InstanceType<typeof RenameKnowledge> | null>(null)
const deleting = ref<InstanceType<typeof DeleteKnowledge> | null>(null)
const heading = ref<HTMLElement | null>(null)

/** After a rename or a delete the card that held the button is gone: the library is read again, and the focus goes to the page's heading. */
async function renamed(old: string, now: string): Promise<void> {
  await reload(true)
  say(RENAME.renamed(old, now))
  await nextTick()
  heading.value?.focus()
}

async function deleted(target: DeleteTarget): Promise<void> {
  await reload(true)
  say(deletedSentence(target.name))
  await nextTick()
  heading.value?.focus()
}

/** After a refusal that only reading mends: the library as it is now, read quietly, under no sentence of the last write. */
async function reread(): Promise<void> {
  say(null)
  await reload(true)
  await nextTick()

  // The card that held the button that opened the dialog may be gone: when nothing holds the focus, the heading takes it.
  const held = document.activeElement

  if (held === null || held === document.body || !held.isConnected) {
    heading.value?.focus()
  }
}
</script>

<template>
  <!-- "New knowledge base" stands at the head's right, as "New skill" does, within the list's measure; under the lead when narrow. -->
  <div class="flex w-full max-w-[1120px] flex-wrap items-center gap-3">
    <div class="flex min-w-0 flex-[1_1_320px] flex-col gap-1">
      <h1 ref="heading" tabindex="-1" class="m-0 text-2xl font-bold leading-8">Knowledge</h1>
      <p class="m-0 max-w-[70ch] text-muted">{{ LIBRARY_LEAD }}</p>
    </div>
    <RouterLink
      v-if="canEdit"
      :to="{ name: 'knowledge-new' }"
      class="flex h-9 flex-none items-center rounded-lg border border-solid border-accent bg-accent px-3.5 font-semibold text-surface no-underline"
    >
      {{ WRITE.newBase }}
    </RouterLink>
  </div>

  <RenameKnowledge v-if="canEdit" ref="renaming" @renamed="renamed" @reread="reread" />
  <DeleteKnowledge v-if="canEdit" ref="deleting" @deleted="deleted" @reread="reread" />

  <PageState :state="state" :done="said">
    <p v-if="data && data.bases.length === 0" class="m-0 text-muted">{{ EMPTY_LIBRARY }}</p>

    <!-- One card a row, kept to the mockups' measure (1120 px) from the frame's left edge, as the skills' list is. -->
    <ul v-if="rows.length > 0" role="list" class="m-0 flex w-full max-w-[1120px] list-none flex-col gap-3 p-0">
      <li v-for="{ base, terms, opens: openable } in rows" :key="base.name" class="flex min-w-0 flex-col rounded-xl border border-line bg-surface">
        <div class="flex flex-wrap items-start gap-x-6 gap-y-3 px-6 py-[18px]">
          <div class="flex min-w-0 flex-[1_1_420px] flex-col gap-1.5">
            <h2 class="m-0 min-w-0 font-mono text-[17px] font-medium leading-[26px] [overflow-wrap:anywhere]">
              <RouterLink v-if="openable" :to="basePageRoute(base.name)" class="text-ink no-underline hover:text-accent">{{ base.name }}</RouterLink>
              <template v-else>{{ base.name }}</template>
            </h2>
            <p v-if="base.documents === 0" class="m-0 flex max-w-[70ch] items-start gap-2 text-warn-ink">
              <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]">
                <path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" />
              </svg>
              <span class="min-w-0 [overflow-wrap:anywhere]">{{ NO_DOCUMENT }}</span>
            </p>
            <p v-if="!base.openable" class="m-0 flex max-w-[70ch] items-start gap-2 text-warn-ink">
              <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]">
                <path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" />
              </svg>
              <span class="min-w-0 [overflow-wrap:anywhere]">{{ RENAME.broken }}</span>
            </p>
            <p v-if="base.description !== null" class="m-0 max-w-[70ch] whitespace-pre-line [overflow-wrap:anywhere]">{{ base.description }}</p>
            <p v-else-if="base.documents > 0" class="m-0 max-w-[70ch] text-muted">{{ NO_DESCRIPTION }}</p>
          </div>
          <RouterLink v-if="openable" :to="basePageRoute(base.name)" class="primary-action h-[34px] px-3">
            Open<span class="sr-only"> {{ base.name }}</span>
          </RouterLink>
          <!-- A base whose stored name breaks the rule has no page: one who may edit renames it, which gives it one, or deletes it. -->
          <div v-else-if="mendable(base)" class="flex flex-none flex-wrap items-center gap-2">
            <button
              type="button"
              class="h-[34px] cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
              @click="renaming?.open({ id: base.id, name: base.name, stamp: base.stamp })"
            >
              {{ RENAME.rename }}<span class="sr-only"> {{ base.name }}</span>
            </button>
            <button
              type="button"
              class="h-[34px] cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
              @click="deleting?.open({ kind: 'base', name: base.name, documents: base.documents, versions: base.held.versions, stamp: base.latest, baseId: base.id, byId: true })"
            >
              {{ WRITE.delete }}<span class="sr-only"> {{ base.name }}</span>
            </button>
          </div>
        </div>
        <!-- Each term has a rule at its left, and the list hides the one at its own left edge: whether the terms stand
             in a row or one under another, a rule stands only between two side by side. -->
        <dl class="m-0 grid grid-cols-[repeat(auto-fit,minmax(min(240px,100%),1fr))] border-t border-line [clip-path:inset(0_0_0_1px)]">
          <div v-for="term in terms" :key="term.term" class="flex min-w-0 flex-col gap-1 border-l border-line px-6 py-3">
            <dt class="text-[13px] font-semibold leading-[18px] text-muted">{{ term.term }}</dt>
            <dd class="m-0 [overflow-wrap:anywhere]" :class="term.quiet ? 'text-muted' : ''">{{ term.value }}</dd>
          </div>
        </dl>
      </li>
    </ul>

    <p class="m-0 max-w-[80ch] text-muted">{{ SOURCES_NOTE }}</p>
  </PageState>
</template>

<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import DeleteSkill from '../components/DeleteSkill.vue'
import PageState from '../components/PageState.vue'
import { focusHeading } from '../navigation'
import { useResource } from '../resource'
import { EMPTY_LIBRARY, filesNote, heldWords, HIDDEN, LIBRARY_LEAD, originWord, problemWords, savedWords, toolsWords } from '../skills/words'
import { deletedSentence, hasPage, heldByRow, hiddenDeleteLabel, takeSkillAnnouncement, WRITE } from '../skills/write'
import type { LibrarySkill, SkillsAnswer } from '../types'

const { data, state, reload } = useResource<SkillsAnswer>(() => 'skills')

/** One term of a skill's row: its heading, what it says, and whether that is a name drawn in the monospaced face. */
interface Term {
  term: string
  value: string
  code: boolean
  quiet: boolean
}

/**
 * What a skill's row says under its heading. A skill saved here that a file hides says no "Held by": the versions
 * counted are those of the name, which the file answers. A skill that cannot be used says what of it could be read.
 */
function termsOf(skill: LibrarySkill): Term[] {
  const terms: Term[] = []

  if (skill.problem === null || skill.tools.length > 0) {
    terms.push({ term: 'Tools it brings', value: toolsWords(skill.tools), code: skill.tools.length > 0, quiet: skill.tools.length === 0 })
  }

  if (!skill.hidden && (skill.problem === null || skill.held.versions > 0)) {
    terms.push({ term: 'Held by', value: heldWords(skill.held), code: false, quiet: skill.held.versions === 0 })
  }

  if (skill.origin === 'files' && skill.path !== null) {
    terms.push({ term: 'Read from', value: skill.path, code: true, quiet: false })
  } else {
    const saved = savedWords(skill.saved_at, skill.author)

    if (saved !== null) {
      terms.push({ term: 'Saved', value: saved, code: false, quiet: false })
    }
  }

  return terms
}

/**
 * The library says which entry a skill's page shows for its name: only that one is linked. A skill saved here that a
 * file hides, a later file of a taken name and a name no address can carry have no page of their own; nor has `new`,
 * which is the address of the form of a new skill. The router writes the name into the address, encoded.
 */
const opens = (skill: LibrarySkill) => skill.openable === true && hasPage(skill.name)
const pageOf = (skill: LibrarySkill) => ({ name: 'skill', params: { name: skill.name } })

const rows = computed(() => (data.value?.skills ?? []).map((skill, index) => ({ skill, key: `${index}:${skill.origin}:${skill.name}`, terms: termsOf(skill), opens: opens(skill) })))
const note = computed(() => (data.value ? filesNote(data.value.paths) : null))
const canEdit = computed(() => data.value?.can?.edit === true)

/** A row a file hides is only deleted here: it has no page of its own, so its Delete stands on its row. */
const deletable = (skill: LibrarySkill) => canEdit.value && skill.origin === 'database' && skill.hidden

// What a delete said, heard once on the page's status line when the library has been read: one made on a skill's page,
// which led here, or one made on a row of this page.
const said = ref<string | null>(takeSkillAnnouncement('skills'))
const deleting = ref<InstanceType<typeof DeleteSkill> | null>(null)

async function deleted(name: string): Promise<void> {
  said.value = deletedSentence(name)
  await reload(true)
  await nextTick()

  const main = document.querySelector('main')

  if (main !== null) {
    await focusHeading(main)
  }
}
</script>

<template>
  <!-- "New skill" stands at the head's right, as S1 has it, within the list's measure; under the lead when narrow. -->
  <div class="flex w-full max-w-[1120px] flex-wrap items-center gap-3">
    <div class="flex min-w-0 flex-[1_1_320px] flex-col gap-1">
      <h1 class="m-0 text-2xl font-bold leading-8">Skills</h1>
      <p class="m-0 max-w-[70ch] text-muted">{{ LIBRARY_LEAD }}</p>
    </div>
    <RouterLink
      v-if="canEdit"
      :to="{ name: 'skill-new' }"
      class="flex h-9 flex-none items-center rounded-lg border border-solid border-accent bg-accent px-3.5 font-semibold text-surface no-underline"
    >
      {{ WRITE.newSkill }}
    </RouterLink>
  </div>
  <DeleteSkill v-if="canEdit" ref="deleting" @deleted="deleted" />

  <PageState :state="state" :done="said">
    <p v-if="data && data.skills.length === 0" class="m-0 text-muted">{{ EMPTY_LIBRARY }}</p>

    <!-- One card a row, kept to the mockups' measure (1120 px) from the frame's left edge, as the heading starts there:
         a wider card would stand sparse across a wide screen. Each is as high as its own content. -->
    <ul v-if="rows.length > 0" role="list" class="m-0 flex w-full max-w-[1120px] list-none flex-col gap-3 p-0">
      <li v-for="{ skill, key, terms, opens: openable } in rows" :key="key" class="flex min-w-0 flex-col rounded-xl border border-line bg-surface">
        <div class="flex flex-wrap items-start gap-x-6 gap-y-3 px-6 py-[18px]">
          <div class="flex min-w-0 flex-[1_1_420px] flex-col gap-1.5">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
              <h2 class="m-0 min-w-0 font-mono text-[17px] font-medium leading-[26px] [overflow-wrap:anywhere]">
                <RouterLink v-if="openable" :to="pageOf(skill)" class="text-ink no-underline hover:text-accent">{{ skill.name }}</RouterLink>
                <template v-else>{{ skill.name }}</template>
              </h2>
              <span class="rounded-md bg-badge px-2 py-px text-xs font-medium leading-4">{{ originWord(skill.origin) }}</span>
            </div>
            <p v-if="skill.problem !== null" class="m-0 flex max-w-[70ch] items-start gap-2 text-warn-ink">
              <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]">
                <path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" />
              </svg>
              <span class="min-w-0 [overflow-wrap:anywhere]">{{ problemWords(skill.problem) }}</span>
            </p>
            <!-- A row a file hides reads as quieter: why first, then its line in the muted ink. -->
            <p v-if="skill.hidden" class="m-0 max-w-[70ch] text-muted">{{ HIDDEN }}</p>
            <p v-if="skill.description !== ''" class="m-0 max-w-[70ch] whitespace-pre-line [overflow-wrap:anywhere]" :class="{ 'text-muted': skill.hidden }">{{ skill.description }}</p>
          </div>
          <RouterLink v-if="openable" :to="pageOf(skill)" class="primary-action h-[34px] px-3">
            Open<span class="sr-only"> {{ skill.name }}</span>
          </RouterLink>
          <!-- In the place Open has on a row with a page, the plain button in the failing ink, as S2 draws Delete. -->
          <button
            v-else-if="deletable(skill)"
            type="button"
            :aria-label="hiddenDeleteLabel(skill.name)"
            class="h-[34px] cursor-pointer rounded-lg border border-solid border-fail bg-surface px-3 font-medium text-fail-ink"
            @click="deleting?.open(skill.name, heldByRow(skill), skill.id)"
          >
            {{ WRITE.delete }}
          </button>
        </div>
        <!-- Each term has a rule at its left, and the list hides the one at its own left edge: whether the terms stand
             in a row or one under another, a rule stands only between two side by side. -->
        <dl v-if="terms.length > 0" class="m-0 grid grid-cols-[repeat(auto-fit,minmax(min(240px,100%),1fr))] border-t border-line [clip-path:inset(0_0_0_1px)]">
          <div v-for="term in terms" :key="term.term" class="flex min-w-0 flex-col gap-1 border-l border-line px-6 py-3">
            <dt class="text-[13px] font-semibold leading-[18px] text-muted">{{ term.term }}</dt>
            <dd class="m-0 [overflow-wrap:anywhere]" :class="[term.code ? 'font-mono text-[13px]' : '', term.quiet ? 'text-muted' : '']">{{ term.value }}</dd>
          </div>
        </dl>
      </li>
    </ul>

    <p v-if="note" class="m-0 max-w-[80ch] text-muted">
      <template v-for="(part, at) in note" :key="at">
        <span v-if="part.code" class="font-mono text-[13px] text-ink [overflow-wrap:anywhere]">{{ part.text }}</span>
        <template v-else>{{ part.text }}</template>
      </template>
    </p>
  </PageState>
</template>

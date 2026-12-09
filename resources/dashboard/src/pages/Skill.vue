<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import DeleteSkill from '../components/DeleteSkill.vue'
import PageState from '../components/PageState.vue'
import StateBadge from '../components/StateBadge.vue'
import VersionHash from '../components/VersionHash.vue'
import { useResource } from '../resource'
import { holderName, holdsWords, originWord, problemWords, savedLine, SKILL_PAGE, toolLine, UNKNOWN_SKILL } from '../skills/words'
import { announceSkill, deletedSentence, keepsNameRule, takeSkillAnnouncement, WRITE } from '../skills/write'
import type { SkillAnswer, SkillHolder } from '../types'

const props = defineProps<{ name: string }>()

const { data, state } = useResource<SkillAnswer>(() => `skills/${encodeURIComponent(props.name)}`)

const skill = computed(() => data.value?.skill ?? null)
const canEdit = computed(() => data.value?.can?.edit === true)
/** A skill written here is edited here; a file's skill is edited in the code, which the page says to one who may edit. */
const writable = computed(() => skill.value !== null && skill.value.origin === 'database' && !skill.value.hidden)
/** One whose stored name breaks the rule for names can only be deleted: decided by the name, never by its problem. */
const editable = computed(() => skill.value !== null && keepsNameRule(skill.value.name))

// What the save that led here says, heard once on the page's status line when the skill has been read.
const said = ref<string | null>(null)
watch(
  () => props.name,
  (name) => {
    said.value = takeSkillAnnouncement(`skill:${name}`)
  },
  { immediate: true },
)

const router = useRouter()
const deleting = ref<InstanceType<typeof DeleteSkill> | null>(null)

/** A deleted skill has no page: the library says so, with the focus on its heading. */
async function deleted(name: string): Promise<void> {
  announceSkill('skills', deletedSentence(name))
  await router.push({ name: 'skills' })
}
const saved = computed(() => (skill.value === null || skill.value.origin === 'files' ? null : savedLine(skill.value.saved_at, skill.value.author)))
const canvasOf = (version: SkillHolder) => ({ name: 'canvas', params: { slug: version.flow.slug, number: String(version.number) } })

const section = 'flex min-w-0 flex-col rounded-xl border border-line bg-surface'
const sectionHead = 'flex flex-col gap-1 border-b border-line px-6 py-4'
</script>

<template>
  <!-- The ways into writing stand at the head's right, as S2 has them, within the page's measure; under it when narrow. -->
  <div class="flex w-full max-w-[1120px] flex-wrap items-start gap-x-6 gap-y-3">
    <div class="flex min-w-0 flex-[1_1_420px] flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex items-center gap-2 text-muted">
        <RouterLink to="/skills" class="text-muted no-underline">Skills</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
      </nav>
      <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
        <h1 class="m-0 min-w-0 font-mono text-2xl font-medium leading-8 [overflow-wrap:anywhere]">{{ name }}</h1>
        <span v-if="skill" class="rounded-md bg-badge px-2 py-px text-xs font-medium leading-4">{{ originWord(skill.origin) }}</span>
      </div>
      <template v-if="skill">
        <!-- What keeps it from being used comes first, under its name, as the library's row puts it. -->
        <p v-if="skill.problem !== null" class="m-0 flex max-w-[70ch] items-start gap-2 text-warn-ink">
          <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]">
            <path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" />
          </svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ problemWords(skill.problem) }}</span>
        </p>
        <p v-if="skill.description !== ''" class="m-0 max-w-[70ch] whitespace-pre-line [overflow-wrap:anywhere]">{{ skill.description }}</p>
        <p v-if="saved" class="m-0 text-muted [overflow-wrap:anywhere]">{{ saved }}</p>
        <p v-if="skill.origin === 'files' && skill.path" class="m-0 text-muted">Read from <span class="font-mono text-[13px] text-ink [overflow-wrap:anywhere]">{{ skill.path }}</span>.</p>
      </template>
    </div>
    <div v-if="skill && canEdit" class="flex flex-wrap items-center gap-2">
      <template v-if="writable">
        <RouterLink v-if="editable" :to="{ name: 'skill-edit', params: { name } }" class="primary-action h-9 px-3.5 font-semibold">{{ WRITE.edit }}</RouterLink>
        <button type="button" class="h-9 cursor-pointer rounded-lg border border-solid border-fail bg-surface px-3.5 font-medium text-fail-ink" @click="deleting?.open(skill.name, skill.versions.length, skill.id)">
          {{ WRITE.delete }}
        </button>
      </template>
      <p v-else-if="skill.origin === 'files'" class="m-0 max-w-[36ch] text-muted">{{ WRITE.filesSkill }}</p>
    </div>
  </div>
  <DeleteSkill v-if="canEdit" ref="deleting" @deleted="deleted" />

  <PageState :state="state" :missing="UNKNOWN_SKILL" :done="said">
    <!-- The instructions beside the tools and the versions, each column at least 420 px; one column below that. The
         whole is kept to the mockups' measure (1120 px) from the frame's left edge, as the library's list is. -->
    <div v-if="skill" class="grid w-full max-w-[1120px] grid-cols-[repeat(auto-fit,minmax(min(420px,100%),1fr))] items-start gap-5">
      <section v-if="skill.instructions !== ''" aria-labelledby="skill-text" :class="section">
        <div :class="sectionHead">
          <h2 id="skill-text" class="m-0 text-base font-bold leading-6">{{ SKILL_PAGE.instructions }}</h2>
          <p class="m-0 text-muted">{{ SKILL_PAGE.instructionsLead }}</p>
        </div>
        <!-- As text, never as markup: its line breaks kept, a long word broken where it must be. -->
        <div class="max-w-[72ch] whitespace-pre-wrap px-6 py-4 [overflow-wrap:anywhere]">{{ skill.instructions }}</div>
      </section>

      <div class="flex min-w-0 flex-col gap-5">
        <section aria-labelledby="skill-tools" :class="section">
          <div :class="sectionHead">
            <h2 id="skill-tools" class="m-0 text-base font-bold leading-6">{{ SKILL_PAGE.tools }}</h2>
            <p class="m-0 text-muted">{{ SKILL_PAGE.toolsLead }}</p>
          </div>
          <p v-if="skill.tools.length === 0" class="m-0 px-6 py-3 text-muted">{{ SKILL_PAGE.noTool }}</p>
          <template v-else>
            <ul role="list" class="m-0 list-none p-0">
              <!-- By place, not by name: a SKILL.md may name a tool twice. A rule between two; its description keeps its
                   line breaks, as Components shows it. -->
              <li v-for="(tool, at) in skill.tools" :key="at" class="flex flex-col gap-0.5 border-b border-line px-6 py-3 last:border-b-0">
                <span class="font-mono text-[13px] font-medium [overflow-wrap:anywhere]">{{ tool.name }}</span>
                <span class="whitespace-pre-wrap [overflow-wrap:anywhere]" :class="toolLine(tool).missing ? 'text-warn-ink' : 'text-muted'">{{ toolLine(tool).text }}</span>
              </li>
            </ul>
            <p class="m-0 border-t border-line px-6 py-3 text-muted">{{ SKILL_PAGE.turns }}</p>
          </template>
        </section>

        <section aria-labelledby="skill-held" :class="section">
          <div :class="sectionHead">
            <h2 id="skill-held" class="m-0 text-base font-bold leading-6">{{ SKILL_PAGE.holders }}</h2>
            <p class="m-0 text-muted">{{ SKILL_PAGE.holdersLead }}</p>
          </div>
          <p v-if="skill.versions.length === 0" class="m-0 px-6 py-3 text-muted">{{ SKILL_PAGE.noHolder }}</p>
          <ul v-else role="list" class="m-0 list-none p-0">
            <li
              v-for="version in skill.versions"
              :key="version.id"
              class="flex flex-wrap items-center gap-x-3 gap-y-1.5 border-b border-line px-6 py-3 last:border-b-0"
            >
              <RouterLink :to="canvasOf(version)" class="min-w-0 font-semibold text-ink no-underline hover:text-accent [overflow-wrap:anywhere]">
                {{ holderName(version) }}
              </RouterLink>
              <VersionHash :hash="version.hash ?? null" />
              <StateBadge :state="version.state" />
              <span class="min-w-0 flex-[1_1_200px]" :class="holdsWords(version).warn ? 'text-warn-ink' : 'text-muted'">{{ holdsWords(version).text }}</span>
            </li>
          </ul>
        </section>
      </div>
    </div>
  </PageState>
</template>

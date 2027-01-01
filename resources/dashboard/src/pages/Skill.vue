<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import CrumbSlash from '../components/CrumbSlash.vue'
import DeleteSkill from '../components/DeleteSkill.vue'
import HeadedPanel from '../components/HeadedPanel.vue'
import HoldersPanel from '../components/HoldersPanel.vue'
import PageState from '../components/PageState.vue'
import WarningNote from '../components/WarningNote.vue'
import { useResource } from '../resource'
import { originWord, problemWords, savedLine, SKILL_HOLDERS, SKILL_PAGE, toolLine, UNKNOWN_SKILL } from '../skills/words'
import { announceSkill, keepsNameRule, takeSkillAnnouncement, WRITE } from '../skills/write'
import { deletedSentence } from '../writing'
import type { SkillAnswer } from '../types'
import { panelWordsClass, wrapClass, libraryPageHeadClass, originBadgeClass, deleteButtonClass, pathsCodeClass } from '../style'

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
</script>

<template>
  <!-- The ways into writing stand at the head's right; under it when narrow. -->
  <div :class="libraryPageHeadClass">
    <div class="flex min-w-0 flex-[1_1_420px] flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex items-center gap-2 text-muted">
        <RouterLink to="/skills" class="text-muted no-underline">Skills</RouterLink>
        <CrumbSlash />
      </nav>
      <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
        <h1 class="m-0 font-mono text-2xl font-medium leading-8" :class="wrapClass">{{ name }}</h1>
        <span v-if="skill" :class="originBadgeClass">{{ originWord(skill.origin) }}</span>
      </div>
      <template v-if="skill">
        <!-- What keeps it from being used comes first, under its name, as the library's row puts it. -->
        <WarningNote v-if="skill.problem !== null" max="70ch">{{ problemWords(skill.problem) }}</WarningNote>
        <p v-if="skill.description !== ''" class="m-0 max-w-[70ch] whitespace-pre-line [overflow-wrap:anywhere]">{{ skill.description }}</p>
        <p v-if="saved" class="m-0 text-muted [overflow-wrap:anywhere]">{{ saved }}</p>
        <p v-if="skill.origin === 'files' && skill.path" class="m-0 text-muted">Read from <span :class="pathsCodeClass">{{ skill.path }}</span>.</p>
      </template>
    </div>
    <div v-if="skill && canEdit" class="flex flex-wrap items-center gap-2">
      <template v-if="writable">
        <RouterLink v-if="editable" :to="{ name: 'skill-edit', params: { name } }" class="primary-action h-9 px-3.5 font-semibold">{{ WRITE.edit }}</RouterLink>
        <button type="button" :class="deleteButtonClass" @click="deleting?.open(skill.name, skill.versions.length, skill.id)">
          {{ WRITE.delete }}
        </button>
      </template>
      <p v-else-if="skill.origin === 'files'" class="m-0 max-w-[36ch] text-muted">{{ WRITE.filesSkill }}</p>
    </div>
  </div>
  <DeleteSkill v-if="canEdit" ref="deleting" @deleted="deleted" />

  <PageState :state="state" :missing="UNKNOWN_SKILL" :done="said">
    <!-- The instructions beside the tools and the versions, each column at least 420 px; one column below that. -->
    <div v-if="skill" class="grid w-full grid-cols-[repeat(auto-fit,minmax(min(420px,100%),1fr))] items-start gap-5">
      <HeadedPanel v-if="skill.instructions !== ''" id="skill-text" :heading="SKILL_PAGE.instructions" :lead="SKILL_PAGE.instructionsLead">
        <!-- As text, never as markup: its line breaks kept, a long word broken where it must be. -->
        <div class="max-w-[72ch] whitespace-pre-wrap px-6 py-4 [overflow-wrap:anywhere]">{{ skill.instructions }}</div>
      </HeadedPanel>

      <div class="flex min-w-0 flex-col gap-5">
        <HeadedPanel id="skill-tools" :heading="SKILL_PAGE.tools" :lead="SKILL_PAGE.toolsLead">
          <p v-if="skill.tools.length === 0" :class="panelWordsClass">{{ SKILL_PAGE.noTool }}</p>
          <template v-else>
            <ul role="list" class="m-0 list-none p-0">
              <!-- By place, not by name: a SKILL.md may name a tool twice. A rule between two; its description keeps its
                   line breaks, as Components shows it. -->
              <li v-for="(tool, at) in skill.tools" :key="at" class="flex flex-col gap-0.5 border-b border-line px-6 py-3 last:border-b-0">
                <span class="font-mono text-[13px] font-medium [overflow-wrap:anywhere]">{{ tool.name }}</span>
                <span class="whitespace-pre-wrap [overflow-wrap:anywhere]" :class="toolLine(tool).missing ? 'text-warn-ink' : 'text-muted'">{{ toolLine(tool).text }}</span>
              </li>
            </ul>
            <p :class="panelWordsClass" class="border-t border-line">{{ SKILL_PAGE.turns }}</p>
          </template>
        </HeadedPanel>

        <HoldersPanel id="skill-held" v-bind="SKILL_HOLDERS" :holders="skill.versions" />
      </div>
    </div>
  </PageState>
</template>

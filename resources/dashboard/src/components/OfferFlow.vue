<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { focusDrawn, focusFirstInvalid } from '../navigation'
import { gaveWords, holdsTool, saveTool, takenRows, TOOL, TOOL_LOST, toolName, type ToolRead, type ToolSays } from '../offers'
import type { usePageWrites } from '../pageWrites'
import { withoutSaid } from '../plain'
import { FLOW_UNREAD } from '../runNow'
import { unshownWords } from '../startFields'
import { formLabelClass, helpClass, inputClass, monoClass, plainListOf, wrapClass } from '../style'
import { useDialogRun } from './dialogRun'
import DialogAlert from './DialogAlert.vue'
import DialogFoot from './DialogFoot.vue'
import DialogForm from './DialogForm.vue'
import FieldFaults from './FieldFaults.vue'
import { faultAria, pathId } from './fields/ids'
import { takenWords } from './fields/inputFields'
import { fieldHelpClass, areaClass, borderOf, fieldNameClass } from './fields/style'
import { DIALOG_WIDTH_WIDE, useModal } from './modal'
import ModalDialog from './ModalDialog.vue'
import RefusedSummary from './RefusedSummary.vue'
import SaidLine from './SaidLine.vue'

/**
 * The window of a flow's tool: its name and what it does, and read only what it takes and gives. It saves from the read
 * it was opened with; a stale save is said with "Read it again", which takes the flow's newest read into the window.
 */
const props = defineProps<{
  flow: { slug: string; name: string }
  tool: ToolRead
  /** Reads the flow again; `tool` is that read once it is answered. */
  reread: () => Promise<boolean>
  write: ReturnType<typeof usePageWrites>['write']
}>()
const emit = defineEmits<{
  saved: []
  /** It closed and the button that opened it has left the page. */
  gone: []
}>()

type Field = keyof ToolSays
const NONE = { name: [], text: [] }

const ids = useId()
const modal = useModal({ gone: () => emit('gone') })
const { busy, dismiss } = modal
const { alert, alertBox, run } = useDialogRun(modal)
const summary = ref<InstanceType<typeof RefusedSummary> | null>(null)
const nameInput = ref<HTMLInputElement | null>(null)

const read = ref(props.tool)
const typed = ref<ToolSays>({ name: '', text: '' })
const problems = ref<Record<Field, string[]>>(NONE)
/** Why the save was stale, or that the read after it failed. */
const stale = ref<string | null>(null)
const reading = ref<string | null>(null)

const words = computed(() =>
  read.value.offer === null
    ? { heading: TOOL.offerHeading(props.flow.name), save: TOOL.offerButton }
    : { heading: TOOL.editHeading(props.flow.name), save: TOOL.save },
)
const rows = computed(() => takenRows(read.value.takes))

const idOf = (field: string): string => pathId(ids, field)
const { errorId, invalid, described } = faultAria<Field>(idOf, (field) => problems.value[field])

/** What the window begins with: the offer as it is read, or a new one named by the flow's slug. */
const begun = ({ offer }: ToolRead): ToolSays => ({ name: offer?.name ?? toolName(props.flow.slug), text: offer?.text ?? '' })

function forget(): void {
  problems.value = NONE
  alert.value = null
  stale.value = null
}

async function open(): Promise<void> {
  read.value = props.tool
  typed.value = begun(props.tool)
  forget()
  await modal.show(() => nameInput.value)
}

/** The flow as it is now, in the window: a field that was typed in keeps what was typed. */
async function readAgain(): Promise<void> {
  if (busy.value) {
    return
  }

  busy.value = true
  const came = await props.reread()
  busy.value = false

  if (!came) {
    stale.value = FLOW_UNREAD

    return
  }

  const before = begun(read.value)
  const now = begun(props.tool)
  const keep = (field: Field): string => (typed.value[field] === before[field] ? now[field] : typed.value[field])
  typed.value = { name: keep('name'), text: keep('text') }
  read.value = props.tool
  forget()
  nameInput.value?.focus()
}

async function submit(): Promise<void> {
  if (busy.value) {
    return
  }

  forget()
  const sent = { ...typed.value }
  const look = { words: TOOL_LOST, wasMade: () => holdsTool(props.tool, sent) }

  await run(
    async () => {
      const outcome = await props.write(() => saveTool(props.flow.slug, sent, read.value.stamp), look, (sentence) => (reading.value = sentence))

      problems.value = outcome.problems
      stale.value = outcome.stale ? outcome.alert : null

      return { done: outcome.done, alert: outcome.stale ? null : outcome.alert }
    },
    () => emit('saved'),
  )

  if (stale.value !== null) {
    await focusDrawn(summary)
  } else if (alert.value === null) {
    focusFirstInvalid(modal.dialog.value, null)
  }
}

defineExpose({ open })
</script>

<template>
  <ModalDialog :modal="modal" class="offer-flow" :labelled-by="`${ids}-heading`" :described-by="`${ids}-lead`" :width="DIALOG_WIDTH_WIDE">
    <DialogForm :ids="ids" :heading="words.heading" wrap @submit="submit">
      <p :id="`${ids}-lead`" class="m-0" :class="wrapClass">{{ TOOL.windowLead }}</p>

      <RefusedSummary
        v-if="stale !== null"
        ref="summary"
        :heading-id="`${ids}-refused`"
        :heading="null"
        :alert="stale"
        :intro="null"
        :listed="false"
        :again="TOOL.readAgain"
        @read-again="readAgain"
      />

      <div class="flex min-w-0 flex-col gap-1">
        <label :for="idOf('name')" :class="formLabelClass">{{ TOOL.name }}</label>
        <input
          :id="idOf('name')"
          ref="nameInput"
          v-model="typed.name"
          type="text"
          spellcheck="false"
          autocomplete="off"
          autocapitalize="off"
          :aria-invalid="invalid('name')"
          :aria-describedby="described('name', idOf('name-help'))"
          :class="[inputClass, borderOf(problems.name.length > 0), monoClass]"
          @input="problems = withoutSaid(problems, 'name')"
        />
        <p :id="idOf('name-help')" :class="fieldHelpClass">{{ TOOL.nameHelp }}</p>
        <FieldFaults :id="errorId('name')" :lines="problems.name" />
      </div>

      <div class="flex min-w-0 flex-col gap-1">
        <label :for="idOf('text')" :class="formLabelClass">{{ TOOL.text }}</label>
        <textarea
          :id="idOf('text')"
          v-model="typed.text"
          rows="3"
          :aria-invalid="invalid('text')"
          :aria-describedby="described('text', idOf('text-help'))"
          :class="[areaClass, borderOf(problems.text.length > 0)]"
          @input="problems = withoutSaid(problems, 'text')"
        ></textarea>
        <p :id="idOf('text-help')" :class="fieldHelpClass">{{ TOOL.textHelp }}</p>
        <FieldFaults :id="errorId('text')" :lines="problems.text" />
      </div>

      <div v-if="rows === null || rows.length > 0" role="group" :aria-labelledby="idOf('takes')" class="flex min-w-0 flex-col gap-1">
        <p :id="idOf('takes')" class="m-0 font-semibold">{{ TOOL.takes }}</p>
        <p v-if="rows === null" :class="helpClass">{{ unshownWords(read.takes!.version, flow.name) }}</p>
        <template v-else>
          <ul role="list" :class="plainListOf('gap-1')">
            <li v-for="row in rows" :key="row.name" :class="wrapClass"><code :class="fieldNameClass">{{ row.name }}</code> · {{ takenWords(row) }}</li>
          </ul>
          <p :class="fieldHelpClass">{{ TOOL.takesHelp(read.shown) }}</p>
        </template>
      </div>

      <div role="group" :aria-labelledby="idOf('gives')" class="flex min-w-0 flex-col gap-1">
        <p :id="idOf('gives')" class="m-0 font-semibold">{{ TOOL.gives }}</p>
        <p class="m-0">{{ TOOL.givesText }}</p>
        <p :class="helpClass">{{ gaveWords(read.wait) }}</p>
      </div>

      <SaidLine :said="null" :reading="reading" />
      <DialogAlert v-if="alert !== null" ref="alertBox">{{ alert }}</DialogAlert>

      <DialogFoot :cancel="TOOL.cancel" :disabled="busy" @cancel="dismiss">
        <button type="submit" :aria-disabled="busy ? 'true' : undefined" class="primary-action h-8 px-3">{{ words.save }}</button>
      </DialogFoot>
    </DialogForm>
  </ModalDialog>
</template>

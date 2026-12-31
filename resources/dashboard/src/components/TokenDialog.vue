<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { focusFirstProblem } from '../navigation'
import { withoutSaid } from '../plain'
import { formLabelClass, helpClass, inputClass, monoClass } from '../style'
import { type MadeOutcome, TOKEN, useShownToken } from '../tokens'
import DialogAlert from './DialogAlert.vue'
import DialogFoot from './DialogFoot.vue'
import FieldFaults from './FieldFaults.vue'
import { faultAria, pathId } from './fields/ids'
import { borderOf, controlClass, labelClass, noteClass } from './fields/style'
import { DIALOG_WIDTH_WIDE, useModal } from './modal'
import ModalDialog from './ModalDialog.vue'
import TokenShown from './TokenShown.vue'

/**
 * The dialog that makes a token of any kind and shows it once, in one `<dialog>` of two steps. The slot holds what the
 * kind asks for beside the name. The token is kept by `useShownToken` alone, and `<TokenShown>` draws it.
 */
const props = defineProps<{
  heading: string
  /** The help under the name. */
  help: string
  /** What is said of the token while it is shown. */
  text: string
  send: (name: string) => Promise<MadeOutcome>
  /** The larger controls of a form with more than the name. */
  roomy?: boolean
  /** Focuses what is asked of the flows in the slot, where that is what is wrong. */
  focusFlows?: () => void
}>()
const emit = defineEmits<{
  made: [name: string]
  failed: []
  /** It closed and the button that opened it has left the page. */
  gone: []
}>()

type Field = 'name' | 'flows'
const NONE = { name: [], flows: [] }

const ids = useId()
const idOf = (part: string): string => pathId(ids, part)
const { token, forget, holding, headingId, textId, shown: shownToken } = useShownToken()
const modal = useModal({ ...holding(() => modal.busy.value, TOKEN.onlyNow), gone: () => emit('gone') })
// The contents exist only while the dialog is open, so each opening starts empty.
const { shown, busy, dismiss } = modal
const nameInput = ref<HTMLInputElement | null>(null)
const alertBox = ref<InstanceType<typeof DialogAlert> | null>(null)
const name = ref('')
const problems = ref<Record<Field, string[]>>(NONE)
const alert = ref<string | null>(null)
const madeName = ref('')
const { errorId, invalid, described } = faultAria<Field>(idOf, (field) => problems.value[field])

async function open(): Promise<void> {
  forget()
  name.value = ''
  madeName.value = ''
  problems.value = NONE
  alert.value = null
  await modal.show(() => nameInput.value)
}

async function submit(): Promise<void> {
  if (busy.value) {
    return
  }

  busy.value = true
  problems.value = NONE
  alert.value = null
  const asked = name.value
  const outcome = await props.send(asked)

  busy.value = false

  if (outcome.token !== null) {
    madeName.value = outcome.made?.name ?? asked
    token.value = outcome.token

    return
  }

  problems.value = { ...NONE, ...outcome.fields }
  alert.value = outcome.alert
  // A lost answer may have made the token: the page reads again, so its list shows one that was.
  emit('failed')
  await nextTick()
  focusFirstProblem(['name', 'flows'], problems.value, { name: () => nameInput.value, flows: () => ({ focus: () => props.focusFlows?.() }) }, alertBox.value)
}

function finish(): void {
  const name = madeName.value

  forget()
  modal.close()
  emit('made', name)
}

/** Other flows are chosen in the slot: what was said of them goes. */
function flowsChanged(): void {
  problems.value = withoutSaid(problems.value, 'flows')
}

// `isOpen` keeps the dialog mounted while it is open, whatever the page reads of the ability meanwhile.
defineExpose({ open, isOpen: computed(() => shown.value), flowsChanged })
</script>

<template>
  <ModalDialog :modal="modal" class="make-token" :labelled-by="headingId" :described-by="shownToken ? textId : undefined" :width="DIALOG_WIDTH_WIDE">
    <form v-if="!shownToken && madeName === ''" class="flex min-w-0 flex-col gap-3.5 p-5" novalidate @submit.prevent="submit">
      <h2 :id="headingId" class="m-0 text-xl font-bold leading-7 [overflow-wrap:anywhere]">{{ heading }}</h2>

      <div class="flex min-w-0 flex-col gap-1">
        <label :for="idOf('name')" :class="roomy ? formLabelClass : labelClass">{{ TOKEN.name }}</label>
        <input
          :id="idOf('name')"
          ref="nameInput"
          v-model="name"
          type="text"
          spellcheck="false"
          autocomplete="off"
          autocapitalize="off"
          :aria-describedby="described('name', idOf('help'))"
          :aria-invalid="invalid('name')"
          :class="[roomy ? inputClass : controlClass, 'box-border', borderOf(problems.name.length > 0), monoClass]"
        />
        <p :id="idOf('help')" :class="roomy ? helpClass : [noteClass, 'text-muted']">{{ help }}</p>
        <FieldFaults :id="errorId('name')" :lines="problems.name" />
      </div>

      <slot :lines="problems.flows" :error-id="errorId('flows')" />

      <DialogAlert v-if="alert !== null" ref="alertBox">{{ alert }}</DialogAlert>

      <DialogFoot :cancel="TOKEN.cancel" :disabled="busy" @cancel="dismiss">
        <button type="submit" :aria-disabled="busy ? 'true' : undefined" class="primary-action h-8 px-3">{{ busy ? TOKEN.making : TOKEN.makeButton }}</button>
      </DialogFoot>
    </form>

    <TokenShown v-else :name="madeName" :token="token" :text="text" @close="finish" />
  </ModalDialog>
</template>

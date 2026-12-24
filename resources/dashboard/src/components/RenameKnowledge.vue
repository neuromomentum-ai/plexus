<script setup lang="ts">
import { focusDrawn } from '../navigation'
import { formLabelClass, helpClass, tallNameInputClass, wrapClass } from '../style'
import { computed, nextTick, ref, useId } from 'vue'
import { put } from '../api'
import { borderOf } from './fields/style'
import { brokenFields, RENAME, renameBody, renameFailure, renameOutcome, WRITE } from '../knowledge/write'
import { nameRefusal } from '../writing'
import { useModal } from './modal'
import DialogAlert from './DialogAlert.vue'
import ModalDialog from './ModalDialog.vue'
import DialogFoot from './DialogFoot.vue'
import DialogForm from './DialogForm.vue'
import { ariaDescribedBy, ariaInvalid } from './fields/ids'
import FieldFaults from './FieldFaults.vue'

/**
 * The dialog that renames a base of the library whose stored name breaks the rule. `open()` takes the row. The page
 * refuses only `new` and a name holding half of a character; the server holds every other rule. While the request
 * is in flight Cancel and Escape do nothing. A refusal only reading mends offers "Read it again", which says `reread`.
 */
const emit = defineEmits<{ renamed: [old: string, now: string]; reread: [] }>()

const ids = useId()
const modal = useModal()
// The contents exist only while the dialog is open, so each opening starts without a refusal.
const { busy, dismiss } = modal
const nameInput = ref<HTMLInputElement | null>(null)
const alertBox = ref<InstanceType<typeof DialogAlert> | null>(null)
const alert = ref<string | null>(null)
const reread = ref(false)
const problems = ref<string[]>([])
const name = ref('')
const row = ref<{ id: number; name: string; stamp: number | null }>({ id: 0, name: '', stamp: null })

const described = computed(() => ariaDescribedBy(`${ids}-help`, problems.value.length > 0 ? `${ids}-error` : ''))

async function open(what: { id: number; name: string; stamp: number | null }): Promise<void> {
  row.value = what
  name.value = ''
  alert.value = null
  reread.value = false
  problems.value = []
  await modal.show(() => nameInput.value)
}

/** After a refusal that only reading mends: the dialog closes, giving the focus back, and the page reads the library again. */
function readAgain(): void {
  modal.readAgain(() => emit('reread'))
}

async function submit(): Promise<void> {
  if (busy.value) {
    return
  }

  alert.value = null
  problems.value = []

  const refused = nameRefusal(name.value) === null ? brokenFields({ name: name.value }).name : [RENAME.newName]

  if (refused.length > 0) {
    problems.value = refused
    await focusDrawn(nameInput)

    return
  }

  busy.value = true
  reread.value = false
  let outcome: ReturnType<typeof renameOutcome>

  try {
    outcome = renameOutcome(200, await put<unknown>(`knowledge-rows/${row.value.id}/name`, renameBody(name.value, row.value.stamp)))
  } catch (error) {
    outcome = renameFailure(error)
  }

  busy.value = false

  if (outcome.renamed) {
    modal.leave()
    emit('renamed', row.value.name, outcome.name ?? name.value)

    return
  }

  problems.value = outcome.problems
  alert.value = outcome.alert
  reread.value = outcome.reread
  await nextTick()

  if (outcome.problems.length > 0) {
    nameInput.value?.focus()
  } else {
    alertBox.value?.focus()
  }
}

defineExpose({ open })
</script>

<template>
  <ModalDialog
    :modal="modal"
    class="rename-knowledge"
    :labelled-by="`${ids}-heading`"
    :described-by="`${ids}-lead`"
  >
    <DialogForm :ids="ids" :heading="RENAME.heading(row.name)" wrap @submit="submit">
      <p :id="`${ids}-lead`" class="m-0" :class="wrapClass">{{ RENAME.lead }}</p>

      <div class="flex min-w-0 flex-col gap-1.5">
        <label :for="`${ids}-name`" :class="formLabelClass">{{ RENAME.nameLabel }}</label>
        <input
          :id="`${ids}-name`"
          ref="nameInput"
          v-model="name"
          type="text"
          aria-required="true"
          spellcheck="false"
          autocomplete="off"
          autocapitalize="off"
          :aria-describedby="described"
          :aria-invalid="ariaInvalid(problems)"
          :class="[tallNameInputClass, borderOf(problems.length > 0)]"
          @input="problems = []"
        />
        <p :id="`${ids}-help`" :class="helpClass">{{ RENAME.nameHelp }}</p>
        <FieldFaults :id="`${ids}-error`" :lines="problems" />
      </div>

      <DialogAlert v-if="alert !== null" ref="alertBox">{{ alert }}</DialogAlert>

      <DialogFoot :cancel="WRITE.cancel" :disabled="busy" @cancel="dismiss">
        <button v-if="reread" type="button" class="primary-action h-8 px-3 font-semibold" @click="readAgain">{{ WRITE.readAgain }}</button>
        <button v-else type="submit" :aria-disabled="busy ? 'true' : undefined" class="primary-action h-8 px-3 font-semibold">
          {{ busy ? RENAME.busy : RENAME.button }}
        </button>
      </DialogFoot>
    </DialogForm>
  </ModalDialog>
</template>

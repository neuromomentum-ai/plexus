<script setup lang="ts">
import { ariaDescribedBy } from './fields/ids'
import { accentButtonClass } from '../style'
import { canvasPlace } from '../navigation'
import { computed, nextTick, ref, useId } from 'vue'
import { useRouter } from 'vue-router'
import { failureOf, post } from '../api'
import { MAKING, outcomeOf, slugOf, statusLine, type Outcome } from '../flows/newFlow'
import { borderOf, controlClass, labelClass, noteClass } from './fields/style'
import { useModal } from './modal'
import ModalDialog from './ModalDialog.vue'
import DialogFoot from './DialogFoot.vue'
import DialogForm from './DialogForm.vue'
import ErrorLine from './ErrorLine.vue'

/**
 * The dialog that makes a flow: a name and a slug, sent as typed. The slug follows the name until the person edits
 * it. The server says what is wrong, field by field. While the request is in flight Escape and Cancel wait, so a
 * flow that is made is never lost to a dismissed dialog.
 */
const router = useRouter()
const ids = useId()
const modal = useModal()
// The dialog's contents exist only while it is open, so each opening starts from empty fields and no sentences.
const { busy, dismiss } = modal
const nameInput = ref<HTMLInputElement | null>(null)
const slugInput = ref<HTMLInputElement | null>(null)
const name = ref('')
const slug = ref('')
const own = ref(false)
const problems = ref<Outcome['fields']>({ slug: null, name: null })
const status = ref('')
const line = computed(() => statusLine(busy.value, status.value))

const describedSlug = computed(() => ariaDescribedBy(`${ids}-help`, problems.value.slug === null ? '' : `${ids}-slug-error`) ?? '')

async function open(): Promise<void> {
  name.value = ''
  slug.value = ''
  own.value = false
  problems.value = { slug: null, name: null }
  status.value = ''
  await modal.show(() => nameInput.value)
}

function typedName(): void {
  problems.value = { ...problems.value, name: null }

  if (!own.value) {
    slug.value = slugOf(name.value)
    problems.value = { ...problems.value, slug: null }
  }
}

function typedSlug(): void {
  own.value = true
  problems.value = { ...problems.value, slug: null }
}

async function submit(): Promise<void> {
  if (busy.value) {
    return
  }

  busy.value = true
  problems.value = { slug: null, name: null }
  status.value = ''

  let outcome: Outcome

  try {
    outcome = outcomeOf(201, await post('flows', { slug: slug.value.trim(), name: name.value.trim() }))
  } catch (error) {
    const fault = failureOf(error)
    outcome = outcomeOf(fault.status, fault.body)
  }

  busy.value = false

  if (outcome.go !== null) {
    // The page moves on, and focus goes where the page puts it.
    modal.leave()
    await router.push(canvasPlace(outcome.go.slug, outcome.go.number))

    return
  }

  problems.value = outcome.fields
  status.value = outcome.status
  await nextTick()

  if (outcome.fields.name !== null) {
    nameInput.value?.focus()
  } else if (outcome.fields.slug !== null) {
    slugInput.value?.focus()
  }
}

defineExpose({ open })
</script>

<template>
  <ModalDialog
    :modal="modal"
    class="new-flow"
    :labelled-by="`${ids}-heading`"
  >
    <DialogForm :ids="ids" heading="New flow" @submit="submit">

      <div class="flex min-w-0 flex-col gap-1">
        <label :for="`${ids}-name`" :class="labelClass">Name</label>
        <input
          :id="`${ids}-name`"
          ref="nameInput"
          v-model="name"
          type="text"
          autocomplete="off"
          :aria-describedby="problems.name === null ? undefined : `${ids}-name-error`"
          :aria-invalid="problems.name === null ? undefined : 'true'"
          :class="[controlClass, borderOf(problems.name !== null)]"
          @input="typedName"
        />
        <ErrorLine v-if="problems.name !== null" :id="`${ids}-name-error`">{{ problems.name }}</ErrorLine>
      </div>

      <div class="flex min-w-0 flex-col gap-1">
        <label :for="`${ids}-slug`" :class="labelClass">Slug</label>
        <input
          :id="`${ids}-slug`"
          ref="slugInput"
          v-model="slug"
          type="text"
          spellcheck="false"
          autocomplete="off"
          autocapitalize="off"
          :aria-describedby="describedSlug"
          :aria-invalid="problems.slug === null ? undefined : 'true'"
          :class="[controlClass, borderOf(problems.slug !== null), 'font-mono text-[13px]']"
          @input="typedSlug"
        />
        <p :id="`${ids}-help`" :class="[noteClass, 'text-muted']">
          Lower-case letters and digits in words joined by hyphens. It is the flow's address and cannot be changed here.
        </p>
        <ErrorLine v-if="problems.slug !== null" :id="`${ids}-slug-error`">{{ problems.slug }}</ErrorLine>
      </div>

      <p role="status" :class="[noteClass, line.tone === 'none' ? '-my-2' : line.tone === 'muted' ? 'text-muted' : 'text-fail-ink']">{{ line.text }}</p>

      <DialogFoot cancel="Cancel" :disabled="busy" @cancel="dismiss">
        <button
          type="submit"
          :aria-disabled="busy ? 'true' : undefined"
          :class="accentButtonClass"
        >
          {{ busy ? MAKING : 'Make the flow' }}
        </button>
      </DialogFoot>
    </DialogForm>
  </ModalDialog>
</template>

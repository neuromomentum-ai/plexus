<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { useRouter } from 'vue-router'
import { failureOf, post } from '../api'
import { MAKING, outcomeOf, slugOf, statusLine, type Outcome } from '../flows/newFlow'
import { borderOf, controlClass, errorClass, labelClass, noteClass } from './fields/style'
import { DIALOG_CLASS, DIALOG_WIDTH, useModal } from './modal'

/**
 * The dialog that makes a flow: a name and a slug, sent as typed. The slug follows the name until the person edits the
 * slug; then it is theirs until the dialog is opened again. The server says what is wrong, field by field; the browser
 * holds none of its rules. While the request is in flight the dialog cannot be closed (Escape and Cancel wait for the
 * answer), so a flow that is made is never lost to a dismissed dialog. `open()` shows it; closing returns focus to
 * what had it, and a flow made takes the page to its canvas.
 */
const router = useRouter()
const ids = useId()
const modal = useModal()
// The dialog's contents exist only while it is open, so each opening starts from empty fields and no sentences.
const { dialog, shown, busy, dismiss } = modal
const nameInput = ref<HTMLInputElement | null>(null)
const slugInput = ref<HTMLInputElement | null>(null)
const name = ref('')
const slug = ref('')
const own = ref(false)
const problems = ref<Outcome['fields']>({ slug: null, name: null })
const status = ref('')
const line = computed(() => statusLine(busy.value, status.value))

const describedSlug = computed(() => [`${ids}-help`, problems.value.slug === null ? '' : `${ids}-slug-error`].filter((part) => part !== '').join(' '))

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
    await router.push({ name: 'canvas', params: { slug: outcome.go.slug, number: String(outcome.go.number) } })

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
  <dialog
    ref="dialog"
    class="new-flow"
    :class="[DIALOG_CLASS, DIALOG_WIDTH]"
    :aria-labelledby="`${ids}-heading`"
    @cancel="modal.cancel"
    @close="modal.closed"
  >
    <form v-if="shown" class="flex min-w-0 flex-col gap-4 p-5" novalidate @submit.prevent="submit">
      <h2 :id="`${ids}-heading`" class="m-0 text-xl font-bold leading-7">New flow</h2>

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
        <p v-if="problems.name !== null" :id="`${ids}-name-error`" :class="errorClass">
          <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ problems.name }}</span>
        </p>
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
        <p v-if="problems.slug !== null" :id="`${ids}-slug-error`" :class="errorClass">
          <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ problems.slug }}</span>
        </p>
      </div>

      <p role="status" :class="[noteClass, line.tone === 'none' ? '-my-2' : line.tone === 'muted' ? 'text-muted' : 'text-fail-ink']">{{ line.text }}</p>

      <div class="flex flex-wrap justify-end gap-2">
        <button
          type="button"
          :aria-disabled="busy ? 'true' : undefined"
          class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
          @click="dismiss"
        >
          Cancel
        </button>
        <button
          type="submit"
          :aria-disabled="busy ? 'true' : undefined"
          class="h-8 cursor-pointer rounded-lg border border-solid border-accent bg-accent px-3 font-semibold text-surface"
        >
          {{ busy ? MAKING : 'Make the flow' }}
        </button>
      </div>
    </form>
  </dialog>
</template>

<script setup lang="ts">
import type { KeptForm } from '../drafts/form'
import { offClass } from './fields/style'

/** The fields of a form whose edits are kept: not to be typed in while the line of kept edits waits. The `foot` under them stays live. */
withDefaults(defineProps<{ form: Pick<KeptForm<unknown>, 'waits'>; gap?: string }>(), { gap: 'gap-5' })
</script>

<template>
  <fieldset :disabled="form.waits.value" class="m-0 flex min-w-0 flex-col border-0 p-0" :class="[gap, offClass]">
    <slot />
  </fieldset>
  <div v-if="$slots.foot" class="mt-5 flex min-w-0 flex-col gap-5">
    <slot name="foot" />
  </div>
</template>

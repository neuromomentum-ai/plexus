<script setup lang="ts">
import KeptState from './KeptState.vue'
import type { KeptForm } from '../drafts/form'
import { KEPT } from '../drafts/offer'

/** What stands by a form's save control while the form holds edits: how they are kept, and that leaving asks where they are not. */
defineProps<{ form: Pick<KeptForm<unknown>, 'place' | 'kept' | 'held' | 'asks'> }>()
</script>

<template>
  <div v-if="form.held.value !== null" class="flex min-w-0 flex-col gap-1 text-muted">
    <KeptState :kept="form.kept" :place="form.place" />
    <p v-if="form.asks.value" class="m-0">{{ KEPT.leaving }}</p>
  </div>
</template>

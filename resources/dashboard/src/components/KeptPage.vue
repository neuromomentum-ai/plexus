<script setup lang="ts">
import KeptOffer from './KeptOffer.vue'
import PageState from './PageState.vue'
import type { KeptForm } from '../drafts/form'
import type { ResourceState } from '../resource'

/** A page whose edits are kept: their line, then what the page says of its state or what it read. */
defineProps<{ form: Pick<KeptForm<unknown>, 'line' | 'lineSays' | 'resume' | 'discard'>; state: ResourceState; missing?: string | null; forbidden?: string | null; done?: string | null }>()
</script>

<template>
  <KeptOffer :form="form" />

  <PageState :state="form.lineSays.value ? 'ready' : state" :missing="missing" :forbidden="forbidden" :done="done">
    <slot v-if="!form.lineSays.value" />
  </PageState>
</template>

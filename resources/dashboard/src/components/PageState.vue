<script setup lang="ts">
import { computed } from 'vue'
import type { ResourceState } from '../resource'

/**
 * `missing`: what the page says of a thing that is not there, in place of the generic sentence; `forbidden`: what it says
 * of a thing the reader may not do here; `done`: what the page says once it is read of a change that led to it (a skill
 * saved or deleted), shown, where nothing is said otherwise.
 */
const props = defineProps<{ state: ResourceState; message?: string | null; missing?: string | null; forbidden?: string | null; done?: string | null }>()

const words: Record<ResourceState, string> = {
  loading: 'Reading…',
  forbidden: 'You may not view this.',
  missing: 'There is no such thing here.',
  failed: 'The dashboard could not read this. Reload the page.',
  ready: '',
}

// The API's own sentence says what is wrong with a request someone wrote by hand; the generic one says nothing of it.
const text = computed(() =>
  props.state === 'failed' && props.message
    ? props.message
    : props.state === 'missing' && props.missing
      ? props.missing
      : props.state === 'forbidden' && props.forbidden
        ? props.forbidden
        : props.state === 'ready' && props.done
          ? props.done
          : words[props.state],
)
const said = computed(() => props.state === 'ready' && Boolean(props.done))
</script>

<template>
  <!-- One element for the whole life of the page, so a screen reader hears the change of its words. -->
  <p
    role="status"
    :class="said ? 'm-0 font-medium text-pass-ink [overflow-wrap:anywhere]' : state === 'ready' ? 'sr-only' : state === 'loading' ? 'm-0 text-muted' : 'm-0 text-fail'"
  >
    {{ text }}
  </p>
  <slot v-if="state === 'ready'" />
</template>

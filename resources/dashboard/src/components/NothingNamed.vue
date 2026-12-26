<script setup lang="ts">
import { KEPT_UNREAD, NOTHING_NAMED } from '../startFields'
import { codeClass, wrapClass } from '../style'

/** What stands in the place of a form where nothing names the fields of the event `name`, or, `unread`, where they could not be read. */
defineProps<{ name: string; unread?: boolean }>()
</script>

<template>
  <p class="m-0 rounded-lg border border-line bg-ground px-3 py-2.5 text-[13px] leading-5" :class="wrapClass">
    {{ (unread ? KEPT_UNREAD : NOTHING_NAMED).before }}<code :class="codeClass">{{ name }}</code>{{ (unread ? KEPT_UNREAD : NOTHING_NAMED).after }}
  </p>
</template>

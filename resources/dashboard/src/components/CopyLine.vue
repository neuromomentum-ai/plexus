<script setup lang="ts">
import { ref } from 'vue'
import { secondaryButton30Class, wrapClass, wrapLineClass } from '../style'
import { copySaid } from '../tokens'

/** A button that copies `text`; a line says whether it could. `block` shows the text, `of` is read after `label`, unseen. */
const props = defineProps<{ label: string; text: string; block?: HTMLElement | null; of?: string }>()

// The line is there from the start, so a screen reader hears it.
const said = ref('')

async function copy(): Promise<void> {
  said.value = await copySaid(props.text, props.block ?? null)
}
</script>

<template>
  <p :class="wrapLineClass">
    <button type="button" :class="secondaryButton30Class" :aria-label="of ? `${label}, ${of}` : undefined" @click="copy">{{ label }}</button>
    <span role="status" class="text-[13px]" :class="wrapClass">{{ said }}</span>
  </p>
</template>

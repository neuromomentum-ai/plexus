<script setup lang="ts">
import { ref } from 'vue'
import { secondaryButton30Class, wrapClass, wrapLineClass } from '../style'
import { copySaid } from '../tokens'

/** A button that copies `text`, with the line that says whether it could; `block` shows the text on the page. */
const props = defineProps<{ label: string; text: string; block?: HTMLElement | null }>()

// The line is there from the start, so a screen reader hears it.
const said = ref('')

async function copy(): Promise<void> {
  said.value = await copySaid(props.text, props.block ?? null)
}
</script>

<template>
  <p :class="wrapLineClass">
    <button type="button" :class="secondaryButton30Class" @click="copy">{{ label }}</button>
    <span role="status" class="text-[13px]" :class="wrapClass">{{ said }}</span>
  </p>
</template>

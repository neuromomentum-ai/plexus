<script setup lang="ts">
import { inject, onMounted, ref } from 'vue'
import { useLeaving } from '../leaving'
import { addressCodeClass, secondaryButtonClass, wrapClass } from '../style'
import { copySaid, SHOWN_TOKEN, TOKEN } from '../tokens'

/**
 * A token made, shown once, held by the dialog's `useShownToken`: `text` says what it is for. It asks before the
 * page is left. The token never goes to a store, an emit, the address, history, web storage, the console or an error.
 */
const props = defineProps<{ name: string; token: string; text: string }>()
defineEmits<{ close: [] }>()

const { headingId, textId, said } = inject(SHOWN_TOKEN)!
const copyButton = ref<HTMLButtonElement | null>(null)
const codeBlock = ref<HTMLElement | null>(null)

said.value = ''
useLeaving(() => (props.token !== '' ? TOKEN.leave(props.name) : null))
onMounted(() => copyButton.value?.focus())

async function copy(): Promise<void> {
  said.value = await copySaid(props.token, codeBlock.value)
}
</script>

<template>
  <div class="flex min-w-0 flex-col gap-3.5 p-5">
    <h2 :id="headingId" class="m-0 text-xl font-bold leading-7 [overflow-wrap:anywhere]">{{ TOKEN.madeHeading(name) }}</h2>
    <p :id="textId" class="m-0" :class="wrapClass">{{ text }}</p>
    <code ref="codeBlock" class="min-h-[2.25rem] select-all" :class="addressCodeClass">{{ token }}</code>
    <p role="status" class="m-0 min-h-[18px] text-[13px]" :class="wrapClass">{{ said }}</p>
    <div class="flex flex-wrap justify-end gap-2">
      <button ref="copyButton" type="button" :class="secondaryButtonClass" @click="copy">{{ TOKEN.copy }}</button>
      <button type="button" class="primary-action h-8 px-3" @click="$emit('close')">{{ TOKEN.close }}</button>
    </div>
  </div>
</template>

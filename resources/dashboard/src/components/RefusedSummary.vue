<script setup lang="ts">
import { ref } from 'vue'
import { headingClass, secondaryButton36Class } from '../style'

/** What a refused save says above a form, with its listed faults as the slot; the focus is moved to it. */
defineProps<{ headingId: string; heading: string | null; alert: string | null; intro: string | null; listed: boolean; again: string | null }>()

const emit = defineEmits<{ readAgain: [] }>()

const box = ref<HTMLElement | null>(null)

defineExpose({ focus: (): void => box.value?.focus() })
</script>

<template>
  <div ref="box" role="alert" tabindex="-1" :aria-labelledby="heading === null ? undefined : headingId" class="flex min-w-0 flex-col gap-2 rounded-xl border border-fail bg-surface px-5 py-4">
    <h2 v-if="heading !== null" :id="headingId" :class="[headingClass, 'text-fail']">{{ heading }}</h2>
    <p v-if="alert !== null" class="m-0 max-w-[80ch] [overflow-wrap:anywhere]">{{ alert }}</p>
    <template v-if="listed">
      <p v-if="intro !== null" class="m-0">{{ intro }}</p>
      <ul class="m-0 flex flex-col gap-1 pl-5"><slot /></ul>
    </template>
    <p v-if="again !== null" class="m-0">
      <button type="button" :class="secondaryButton36Class" @click="emit('readAgain')">{{ again }}</button>
    </p>
  </div>
</template>

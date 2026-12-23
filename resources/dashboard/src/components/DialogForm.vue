<script setup lang="ts">
/** The form of a dialog: its heading under `${ids}-heading`, then the body in the slot. `wrap` lets a long heading break anywhere. */
defineProps<{ ids: string; heading: string; wrap?: boolean }>()

const emit = defineEmits<{ submit: [] }>()
</script>

<template>
  <form class="flex min-w-0 flex-col gap-4 p-5" novalidate @submit.prevent="emit('submit')">
    <h2 :id="`${ids}-heading`" class="m-0 text-xl font-bold leading-7" :class="wrap ? '[overflow-wrap:anywhere]' : undefined">{{ heading }}</h2>
    <slot />
  </form>
</template>

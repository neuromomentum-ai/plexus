<script setup lang="ts">
/** The warning triangle on a 14 or 16 unit drawing, `size` px wide; `split` draws the sign inside the 14 unit one as a second path. */
defineProps<{ size: number } & ({ drawing: 14; split?: boolean } | { drawing: 16; split?: false })>()
</script>

<template>
  <svg aria-hidden="true" :width="size" :height="size" :viewBox="`0 0 ${drawing} ${drawing}`">
    <template v-if="drawing === 16">
      <path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" />
    </template>
    <template v-else-if="split">
      <path d="M7 1.5L13 12.5H1Z" />
      <path d="M7 5.5v3.2M7 10.6v.1" />
    </template>
    <template v-else>
      <path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" />
    </template>
  </svg>
</template>

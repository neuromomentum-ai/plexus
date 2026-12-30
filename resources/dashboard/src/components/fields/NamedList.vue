<script setup lang="ts" generic="T extends { name: string }">
/** A list of named values that is read, not edited: each name with what the slot draws under it. */
defineProps<{ label: string; rows: readonly T[] }>()
defineSlots<{ default(props: { row: T }): unknown }>()
</script>

<template>
  <dl :aria-label="label" class="m-0 flex flex-col gap-2 text-[13px] leading-[18px]">
    <div v-for="(row, index) in rows" :key="index" class="flex min-w-0 flex-col gap-0.5">
      <dt class="font-mono font-medium [overflow-wrap:anywhere]">{{ row.name }}</dt>
      <dd class="m-0 min-w-0"><slot :row="row" /></dd>
    </div>
  </dl>
</template>

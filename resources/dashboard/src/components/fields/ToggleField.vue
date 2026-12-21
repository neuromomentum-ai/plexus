<script setup lang="ts">
import type { Field } from '../../types'

/** `refused` marks the box at fault, for a sentence said under it by its holder. */
defineProps<{ field: Field; value: unknown; id: string; describedBy: string; refused?: boolean }>()
const emit = defineEmits<{ update: [value: unknown] }>()
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <label :for="id" class="flex min-w-0 cursor-pointer items-start gap-2 py-1 text-[13px] font-medium leading-[18px] text-ink">
      <input
        :id="id"
        type="checkbox"
        :checked="value === true"
        :aria-describedby="describedBy || undefined"
        :aria-invalid="refused === true ? 'true' : undefined"
        class="mt-px size-4 flex-none cursor-pointer accent-ink"
        @change="emit('update', ($event.target as HTMLInputElement).checked)"
      />
      <span class="min-w-0 break-words">{{ field.label }}</span>
    </label>
  </div>
</template>

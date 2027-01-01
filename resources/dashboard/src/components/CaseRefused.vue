<script setup lang="ts">
import { ref } from 'vue'
import RefusedSummary from './RefusedSummary.vue'
import { CASES, type PlacedFault, type Summary } from '../cases/page'
import { showControl } from '../navigation'

/** The refused summary above a case or set form: its faults as links to their fields. `ids`: the form's id; `idOf`: a field's id. */
defineProps<{ ids: string; summary: Summary | null; items: PlacedFault[]; idOf: (path: string) => string }>()

const emit = defineEmits<{ readAgain: [] }>()

const box = ref<InstanceType<typeof RefusedSummary> | null>(null)

defineExpose({ focus: (): void => box.value?.focus() })
</script>

<template>
  <RefusedSummary
    v-if="summary !== null"
    ref="box"
    :heading-id="`${ids}-refused`"
    :heading="summary.heading"
    :alert="summary.alert"
    :intro="summary.intro"
    :listed="items.length > 0"
    :again="summary.stale ? CASES.readAgain : null"
    @read-again="emit('readAgain')"
  >
    <li v-for="(item, at) in items" :key="at" class="[overflow-wrap:anywhere]">
      <template v-if="item.target !== null">
        <a :href="`#${idOf(item.target)}`" class="text-ink underline" @click.prevent="showControl(idOf(item.target), 'center')">{{ item.label }}</a>: {{ item.text }}
      </template>
      <template v-else>{{ item.text }}</template>
    </li>
  </RefusedSummary>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { fieldsOf, type Field } from '../output'
import SettingValue from './SettingValue.vue'

/**
 * A reply's fields beside its text, what a flow's output node carries (`kind`, `lang`, a draft's `subject`), each as
 * stored; nothing when there are none. A turn's other input is listed the same way: `fields` in place of `output`, with
 * no heading of its own, `of` naming whose they are.
 */
const props = withDefaults(defineProps<{ output?: unknown; fields?: Field[]; heading?: string | null; of?: string }>(), {
  fields: undefined,
  heading: 'The rest of the output',
  of: 'the output',
})

const shown = computed(() => props.fields ?? fieldsOf(props.output))
</script>

<template>
  <div v-if="shown.length > 0" class="flex min-w-0 flex-col gap-1">
    <h3 v-if="heading" class="m-0 text-[13px] font-semibold leading-[18px] text-muted">{{ heading }}</h3>
    <dl class="m-0 flex min-w-0 flex-col gap-1.5">
      <div v-for="field in shown" :key="field.key" class="flex min-w-0 flex-wrap items-baseline gap-x-3 gap-y-1">
        <dt class="break-all font-mono text-[13px] font-medium">{{ field.key }}</dt>
        <dd class="m-0 min-w-0 max-w-full flex-[1_1_auto] sm:flex-[1_1_240px]">
          <SettingValue :value="field.value" :set="true" :label="`${field.key}, ${of}`" tone="plain" />
        </dd>
      </div>
    </dl>
  </div>
</template>

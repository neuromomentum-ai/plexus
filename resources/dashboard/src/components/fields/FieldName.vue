<script setup lang="ts">
import { computed } from 'vue'
import { kindOf } from '../../runInputForm'
import { typeWords, type InputField } from './inputFields'
import { fieldNameClass } from './style'

/** What stands over a field of an input: its name in code and its type in words. */
const props = defineProps<{ field: InputField }>()

/** Ticks leave their values out, since each value stands beside its tick. */
const words = computed(() => typeWords(kindOf(props.field) === 'ticks' ? { ...props.field, values: [] } : props.field))
</script>

<template>
  <code :class="fieldNameClass">{{ field.name }}</code>
  {{ ' ' }}<span class="text-[13px] leading-[18px] text-muted">{{ words }}</span>
</template>

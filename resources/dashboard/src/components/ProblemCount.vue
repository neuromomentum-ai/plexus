<script setup lang="ts">
import { count } from '../format'
import { boldIconClass } from '../style'
import TriangleMark from './TriangleMark.vue'

/** How many problems a step or a group of its panel has, with the mark of a fault; what holds it sets it in a row. */
defineProps<{ problems: number }>()
</script>

<template>
  <TriangleMark :size="14" :drawing="14" split :class="boldIconClass" />
  {{ count(problems, 'problem') }}
</template>

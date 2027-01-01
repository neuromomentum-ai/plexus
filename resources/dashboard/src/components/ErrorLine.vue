<script setup lang="ts">
import { lineIconLowClass, wrapClass } from '../style'
import { errorClass } from './fields/style'
import TriangleMark from './TriangleMark.vue'

/** A sentence said of a field, with the mark that is not the ink alone, or with the words only when `bare`; the words are the slot. */
defineProps<{ id?: string; role?: string; bare?: boolean }>()
</script>

<template>
  <p :id="id" :role="role" :class="errorClass">
    <TriangleMark v-if="!bare" :size="14" :drawing="14" :class="lineIconLowClass" />
    <span :class="wrapClass"><slot /></span>
  </p>
</template>

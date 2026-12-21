<script setup lang="ts">
import { computed, useId } from 'vue'
import { ANSWER, lines, listed, reasonSentence, stored } from './fields/answer'
import AlsoStored from './fields/AlsoStored.vue'
import { STORED_ONLY } from './fields/StoredOnly.vue'
import { noteClass } from './fields/style'
import JsonBlock from './JsonBlock.vue'
import TakenFields from './TakenFields.vue'

/** A stored structured answer in words, read only: a line a field and the keys the rows do not draw, else as stored with why. */
const props = defineProps<{ value: unknown }>()

const ids = useId()
const read = computed(() => listed(props.value))
const answer = computed(() => ('reason' in read.value ? null : read.value))
const reason = computed(() => ('reason' in read.value ? reasonSentence(read.value.reason) : ''))
const kept = computed(() => (answer.value === null ? [] : stored(answer.value).map(({ path, value }) => ({ path, value }))))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-2">
    <template v-if="answer !== null">
      <TakenFields v-if="answer.fields.length > 0" :lines="lines(answer)" />
      <p v-else :class="[noteClass, 'text-muted']">{{ ANSWER.noField }}</p>
      <AlsoStored :id="`${ids}-also`" :label="ANSWER.alsoStored" :help="ANSWER.alsoStoredHelp" :entries="kept" read-only />
    </template>
    <template v-else>
      <JsonBlock :value="value" />
      <p :class="[noteClass, 'text-muted']">{{ STORED_ONLY }} {{ reason }}</p>
    </template>
  </div>
</template>

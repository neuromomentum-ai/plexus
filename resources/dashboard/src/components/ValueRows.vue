<script setup lang="ts">
import { computed, ref } from 'vue'
import { holdsNothing, ITEMS_SHOWN, VALUE, type ValueRead } from '../output'
import { emptyQuoted } from '../plain'
import { wrapClass } from '../style'
import LongText from './LongText.vue'
import ShowMore from './ShowMore.vue'

const VALUE_FOLD = 400
const VALUE_LINES = 6

/**
 * A value read into rows: a name and its value, a list as numbered items, fields under fields. `label` names the whole
 * value and `name` the row or item being drawn; a name stands over its value where the container `value` is narrow.
 * `whole` folds no text and holds back no item.
 */
const props = defineProps<{ read: ValueRead; label: string; name?: string; whole?: boolean }>()

const all = ref(false)

const held = computed(() => (props.read.kind === 'items' ? props.read.items : []))
const heldBack = computed(() => !props.whole && held.value.length > ITEMS_SHOWN)
const items = computed(() => (heldBack.value && !all.value ? held.value.slice(0, ITEMS_SHOWN) : held.value))
const region = computed(() => (props.name === undefined ? props.label : `${props.name}, ${props.label}`))
const itemName = (at: number): string => (props.name === undefined ? String(at + 1) : `${props.name} ${at + 1}`)
</script>

<template>
  <!-- Text, never markup. -->
  <template v-if="read.kind === 'text'">
    <LongText v-if="!whole && read.text.length > VALUE_FOLD" :text="read.text" :over="VALUE_FOLD" :lines="VALUE_LINES" :label="region" bare />
    <!-- Nothing of it could be seen without its quotes. -->
    <span v-else-if="read.text.trim() === ''" class="whitespace-pre-wrap font-mono text-[13px]">{{ JSON.stringify(read.text) }}</span>
    <p v-else class="m-0 whitespace-pre-wrap" :class="wrapClass">{{ read.text }}</p>
  </template>
  <span v-else-if="read.kind === 'word'" :class="[wrapClass, read.word === VALUE.nothing ? 'text-muted' : '']">{{ read.word }}</span>
  <span v-else-if="holdsNothing(read)" class="text-muted">{{ VALUE.empty }}</span>
  <dl v-else-if="read.kind === 'fields'" class="m-0 grid min-w-0 grid-cols-[fit-content(40%)_minmax(0,1fr)] items-baseline gap-x-4 gap-y-1.5 @max-[480px]/value:grid-cols-[minmax(0,1fr)] @max-[480px]/value:gap-y-0.5">
    <!-- Keyed by place: two rows can have one name. -->
    <div v-for="(row, at) in read.rows" :key="at" class="contents">
      <dt class="break-all font-mono text-[13px] font-medium">{{ emptyQuoted(row.name) }}</dt>
      <!-- Where names stand over their values, fields under a name stand in from it. -->
      <dd class="m-0 min-w-0 @max-[480px]/value:pb-1.5" :class="row.value.kind === 'fields' ? '@max-[480px]/value:pl-3' : ''">
        <ValueRows :read="row.value" :label="region" :name="emptyQuoted(row.name)" :whole="whole" />
      </dd>
    </div>
  </dl>
  <div v-else class="flex min-w-0 flex-col items-start gap-1">
    <span class="text-[13px] text-muted">{{ VALUE.items(held.length) }}</span>
    <ol class="m-0 flex w-full list-none flex-col gap-1.5 p-0">
      <li v-for="(item, at) in items" :key="at" class="flex min-w-0 items-start gap-3">
        <span class="flex-none font-mono text-[13px] text-muted">{{ at + 1 }}</span>
        <div class="min-w-0 flex-1 border-l border-line pl-3">
          <ValueRows :read="item" :label="label" :name="itemName(at)" :whole="whole" />
        </div>
      </li>
    </ol>
    <ShowMore v-if="heldBack" :open="all" :more="VALUE.showAllItems(held.length)" @press="all = !all" />
  </div>
</template>

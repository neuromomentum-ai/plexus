<script setup lang="ts">
/** A main part and a side, laid by the width of their own box. A form's side stays in view. */
const props = withDefaults(defineProps<{ shape: 'read' | 'form' | 'writing' | 'wide'; side?: boolean }>(), { side: true })

const stackClass = 'flex min-w-0 flex-col'
/** A wide page keeps the closer spacing its sections have under 640 px. */
const gapClass = props.shape === 'wide' ? 'gap-5 max-sm:gap-4' : 'gap-5'
const stickyClass =
  '@min-[1280px]/side:sticky @min-[1280px]/side:top-5 @min-[1280px]/side:max-h-[calc(100dvh-40px)] @min-[1280px]/side:overflow-y-auto'

/** Where each part stands in two columns where something stands over the side. */
const at1280 = {
  rows: '@min-[1280px]/side:grid-rows-[auto_1fr]',
  main: '@min-[1280px]/side:col-start-1 @min-[1280px]/side:row-start-1 @min-[1280px]/side:row-end-3',
  before: '@min-[1280px]/side:col-start-2 @min-[1280px]/side:row-start-1',
  under: '@min-[1280px]/side:col-start-2 @min-[1280px]/side:row-start-2',
}
const at1460 = {
  rows: '@min-[1460px]/side:grid-rows-[auto_1fr]',
  main: '@min-[1460px]/side:col-start-1 @min-[1460px]/side:row-start-1 @min-[1460px]/side:row-end-3',
  before: '@min-[1460px]/side:col-start-2 @min-[1460px]/side:row-start-1',
  under: '@min-[1460px]/side:col-start-2 @min-[1460px]/side:row-start-2',
}

const shapes = {
  read: {
    one: 'grid-cols-[minmax(0,1fr)]',
    two: '@min-[1280px]/side:grid-cols-[minmax(0,1fr)_minmax(320px,520px)]',
    places: at1280,
    sticky: '',
  },
  wide: {
    one: 'grid-cols-[minmax(0,1fr)]',
    two: '@min-[1460px]/side:grid-cols-[minmax(0,1fr)_minmax(320px,520px)]',
    places: at1460,
    sticky: '',
  },
  form: {
    one: 'grid-cols-[minmax(0,960px)]',
    two: '@min-[1280px]/side:grid-cols-[minmax(0,960px)_minmax(300px,1fr)]',
    places: at1280,
    sticky: stickyClass,
  },
  writing: {
    one: 'grid-cols-[minmax(0,880px)]',
    two: '@min-[1280px]/side:grid-cols-[minmax(0,880px)_minmax(300px,1fr)]',
    places: at1280,
    sticky: stickyClass,
  },
}
</script>

<template>
  <div class="@container/side w-full min-w-0">
    <div
      class="grid items-start"
      :class="[gapClass, shapes[props.shape].one, props.side && shapes[props.shape].two, props.side && $slots.before && shapes[props.shape].places.rows]"
    >
      <div v-if="props.side && $slots.before" :class="[stackClass, gapClass, shapes[props.shape].places.before]">
        <slot name="before" />
      </div>
      <div :class="[stackClass, gapClass, props.side && $slots.before && shapes[props.shape].places.main]">
        <slot />
      </div>
      <div v-if="props.side" :class="[stackClass, gapClass, shapes[props.shape].sticky, $slots.before && shapes[props.shape].places.under]">
        <slot name="side" />
      </div>
    </div>
  </div>
</template>

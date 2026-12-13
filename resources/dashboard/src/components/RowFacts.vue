<template>
  <!-- A muted line of facts, one an element of the slot: it wraps between them. The point after each but the last is drawn, so it is for the eye alone. -->
  <div
    class="flex flex-wrap items-baseline gap-x-1.5 text-muted [&>:not(:last-child)]:after:ml-1.5 [&>:not(:last-child)]:after:inline-block [&>:not(:last-child)]:after:rounded-full [&>:not(:last-child)]:after:border-[1.5px] [&>:not(:last-child)]:after:border-line-strong [&>:not(:last-child)]:after:align-middle"
  >
    <slot />
  </div>
</template>

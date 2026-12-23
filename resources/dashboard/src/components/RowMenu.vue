<script setup lang="ts">
import { item as menuItem, type CloseHow } from '../graph/menus'
import ContextMenu from './ContextMenu.vue'

/** The menu of a row in the flows' times and triggers: its actions, opened at a point beside the button that opened it. */
defineProps<{
  menu: { at: { x: number; y: number }; opener: HTMLElement }
  row: { menu: string; actions: { action: string; word: string }[] }
}>()
const emit = defineEmits<{ choose: [action: string]; close: [how: CloseHow] }>()
</script>

<template>
  <ContextMenu
    :name="row.menu"
    :items="row.actions.map(({ action, word }) => menuItem(action, word, 0))"
    :at="menu.at"
    to-left
    :toggle="menu.opener"
    @choose="emit('choose', $event)"
    @close="emit('close', $event)"
  />
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { outcomeOfSend, post } from '../api'
import { madeOutcome, type MadeOutcome, TOKEN } from '../tokens'
import TokenDialog from './TokenDialog.vue'

/** The dialog that makes a webhook token for a flow and shows it once. */
const props = defineProps<{ slug: string }>()
defineEmits<{ made: [name: string]; failed: []; gone: [] }>()

const dialog = ref<InstanceType<typeof TokenDialog> | null>(null)

const send = (name: string): Promise<MadeOutcome> =>
  outcomeOfSend(() => post<unknown>(`flows/${encodeURIComponent(props.slug)}/hook-tokens`, { name }), madeOutcome, 201)

defineExpose({ open: async (): Promise<void> => dialog.value?.open(), isOpen: computed(() => dialog.value?.isOpen === true) })
</script>

<template>
  <TokenDialog ref="dialog" :heading="TOKEN.nameHeading(slug)" :help="TOKEN.nameHelp" :text="TOKEN.madeText(slug)" :send="send" @made="(name) => $emit('made', name)" @failed="$emit('failed')" @gone="$emit('gone')" />
</template>

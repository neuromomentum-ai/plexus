<script setup lang="ts">
import { computed } from 'vue'
import type { GraphNode } from '../../types'
import type { PieceState } from '../../values/offered'
import { said } from '../../values/editor'
import { drawable, pathWords, piecesOf } from '../../values/path'

/** A stored text with values, read only: its words, and each value of the run as a piece in the server's state. */
const props = defineProps<{ text: string; node: GraphNode }>()

/** A part of words has no path; a piece has its path, its words and its state. */
interface Part {
  path: string | null
  words: string
  state: PieceState | null
}

const parts = computed((): Part[] => {
  const found: Part[] = []
  let at = 0

  for (const piece of piecesOf(props.text).filter((one) => drawable(one, props.text))) {
    found.push({ path: null, words: props.text.slice(at, piece.from), state: null })
    found.push({ path: piece.path, words: pathWords(piece.path), state: props.node.states?.[piece.path] ?? null })
    at = piece.to
  }

  found.push({ path: null, words: props.text.slice(at), state: null })

  return found.filter((part) => part.path !== null || part.words !== '')
})
</script>

<template>
  <span class="whitespace-pre-wrap [overflow-wrap:anywhere]"
    ><template v-for="(part, i) in parts" :key="i"
      ><span v-if="part.path !== null" :class="part.state === null ? 'cm-piece' : `cm-piece cm-piece-${part.state}`" :data-path="part.path"
        ><span aria-hidden="true">{{ part.words }}</span
        ><span class="sr-only">{{ said({ words: part.words, state: part.state }) }}</span></span
      ><template v-else>{{ part.words }}</template></template
    ></span
  >
</template>

<script setup lang="ts">
import type { LinePart } from '../lineParts'
import { codeClass, runLink } from '../style'

/**
 * A line in its parts: words as they are, names in the mono face, and links where a part leads somewhere. `code` is the
 * look of a name, `link` that of a link in words.
 */
withDefaults(defineProps<{ parts: readonly LinePart[]; code?: string; link?: string }>(), { code: codeClass, link: runLink })
</script>

<template>
  <template v-for="(part, p) in parts" :key="p">
    <template v-if="typeof part === 'string'">{{ part }}</template>
    <template v-else-if="'code' in part"
      ><RouterLink v-if="part.to !== undefined" :to="part.to" class="text-ink underline"><code :class="code">{{ part.code }}</code></RouterLink
      ><code v-else :class="code">{{ part.code }}</code></template
    >
    <RouterLink v-else-if="part.to !== undefined" :to="part.to" :class="part.strong === true ? 'font-semibold text-ink underline' : link">{{ part.text }}</RouterLink>
    <b v-else-if="part.strong === true" class="font-semibold text-ink">{{ part.text }}</b>
    <template v-else>{{ part.text }}</template>
  </template>
</template>

<script setup lang="ts">
import PageState from '../components/PageState.vue'
import { useResource } from '../resource'
import { broughtByWords, toolDescription } from '../skills/words'
import type { Registry } from '../types'
import { monoClass } from '../style'

const { data: registry, state } = useResource<Registry>(() => 'registry')

const lists = (r: Registry) => [
  { title: 'Guards', names: r.guards },
  { title: 'History builders', names: r.histories },
  { title: 'Sources', names: r.sources },
  { title: 'Priced models', names: r.models },
]

/**
 * Each registered tool with its description as the model is given it and the usable library skills that bring it. An
 * answer without the details (one not made by this package's server) lists each tool by its name alone.
 */
const tools = (r: Registry) =>
  Array.isArray(r.tool_details)
    ? r.tool_details.map((tool) => ({ name: tool.name, description: toolDescription(tool.description), brought: broughtByWords(tool.brought_by) }))
    : r.tools.map((name) => ({ name, description: null, brought: null }))

const yesNo = (value: boolean) => (value ? 'Yes' : 'No')

const cell = 'px-4 py-3 sm:px-6'
</script>

<template>
  <h1 class="m-0 text-2xl font-bold leading-8">Components</h1>

  <PageState :state="state">
    <template v-if="registry">
      <section class="flex flex-col gap-3">
        <h2 class="m-0 text-xl font-bold leading-7">Node types</h2>
        <div
          tabindex="0"
          role="region"
          aria-labelledby="node-types-caption"
          class="relative overflow-x-auto rounded-xl border border-line bg-surface"
        >
          <table class="w-full border-collapse text-left">
            <caption id="node-types-caption" class="sr-only">Node types</caption>
            <thead>
              <tr class="border-b border-line text-[13px] text-muted">
                <th scope="col" :class="cell" class="font-semibold">Type</th>
                <th scope="col" :class="cell" class="font-semibold">Starts a run</th>
                <th scope="col" :class="cell" class="font-semibold">Calls a model</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="node in registry.nodes" :key="node.type" class="border-b border-line last:border-b-0">
                <td :class="[cell, monoClass]">{{ node.type }}</td>
                <td :class="cell">{{ yesNo(node.trigger) }}</td>
                <td :class="cell">{{ yesNo(node.calls_model) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <section aria-labelledby="tools-heading" class="flex flex-col gap-3">
        <h2 id="tools-heading" class="m-0 text-xl font-bold leading-7">Tools</h2>
        <p v-if="tools(registry).length === 0" class="m-0 text-muted">None registered.</p>
        <ul v-else role="list" class="m-0 flex list-none flex-col rounded-xl border border-line bg-surface p-0">
          <li v-for="tool in tools(registry)" :key="tool.name" class="flex min-w-0 flex-col gap-1 border-b border-line px-6 py-3 last:border-b-0">
            <span class="font-mono text-[13px] font-medium [overflow-wrap:anywhere]">{{ tool.name }}</span>
            <p
              v-if="tool.description !== null"
              class="m-0 max-w-[80ch] whitespace-pre-wrap [overflow-wrap:anywhere]"
              :class="tool.description.missing ? 'text-muted' : ''"
            >{{ tool.description.text }}</p>
            <p v-if="tool.brought !== null" class="m-0 text-muted [overflow-wrap:anywhere]">{{ tool.brought }}</p>
          </li>
        </ul>
      </section>

      <section v-for="list in lists(registry)" :key="list.title" class="flex flex-col gap-3">
        <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
          <h2 class="m-0 text-xl font-bold leading-7">{{ list.title }}</h2>
          <!-- The priced models' prices, and which of them a node may choose, are set on the Settings page. -->
          <RouterLink v-if="list.title === 'Priced models'" :to="{ name: 'settings' }" class="text-ink underline">Set in Settings</RouterLink>
        </div>
        <p v-if="list.names.length === 0" class="m-0 text-muted">None registered.</p>
        <ul v-else class="m-0 flex list-none flex-wrap gap-2 p-0">
          <li
            v-for="name in list.names"
            :key="name"
            class="rounded-lg border border-line bg-surface px-3 py-1 font-mono text-[13px]"
          >
            {{ name }}
          </li>
        </ul>
      </section>
    </template>
  </PageState>
</template>

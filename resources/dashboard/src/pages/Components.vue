<script setup lang="ts">
import PageState from '../components/PageState.vue'
import { useResource } from '../resource'
import type { Registry } from '../types'
import { monoClass } from '../style'
import { plainWords } from '../values/cases'

const { data: registry, state } = useResource<Registry>(() => 'registry')

const lists = (r: Registry) => [
  { title: 'Guards', names: r.guards },
  { title: 'History builders', names: r.histories },
  { title: 'Sources', names: r.sources },
  { title: 'Priced models', names: r.models },
]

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
                <td :class="cell">{{ plainWords(node.trigger) }}</td>
                <td :class="cell">{{ plainWords(node.calls_model) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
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

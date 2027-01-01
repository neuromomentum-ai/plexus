<script setup lang="ts">
import { highestText, modelSource, priceText, SETTINGS, usedByLine, usedByWords } from '../settings/page'
import type { CatalogEntry } from '../types'
import { chipClass, configChipClass, hereChipClass, settingsCellClass, settingsHeadClass } from '../style'
import ModelActions from './ModelActions.vue'
import ModelName from './ModelName.vue'

/** The models of Settings' catalog, drawn with no element around them; the buttons only where they may be changed. */
defineProps<{ models: CatalogEntry[]; editable: boolean }>()
const emit = defineEmits<{ on: [model: CatalogEntry]; edit: [model: CatalogEntry]; remove: [model: CatalogEntry]; back: [model: CatalogEntry] }>()

const priced = (model: CatalogEntry, key: 'input' | 'output' | 'cache_read') => (model.prices === null ? SETTINGS.noPrice : priceText(model.prices[key]))
const priceLine = (model: CatalogEntry) => (model.prices === null ? SETTINGS.noPrice : `${priceText(model.prices.input)} in / ${priceText(model.prices.output)} out`)
const plexusChip = `${chipClass} border border-dashed border-line-strong bg-badge text-muted`
const modelChip = (model: CatalogEntry) => (model.added || model.from === 'here' ? hereChipClass : model.from === 'config' ? configChipClass : plexusChip)
</script>

<template>
  <!-- From lg, a table; narrower, a list. -->
  <table class="w-full border-collapse text-left max-lg:hidden">
    <thead>
      <tr>
        <th scope="col" :class="settingsHeadClass">{{ SETTINGS.modelHead }}</th>
        <th scope="col" :class="settingsHeadClass">{{ SETTINGS.providerHead }}</th>
        <th scope="col" :class="[settingsHeadClass, 'text-right']">{{ SETTINGS.input }}</th>
        <th scope="col" :class="[settingsHeadClass, 'text-right']">{{ SETTINGS.output }}</th>
        <th scope="col" :class="[settingsHeadClass, 'text-right']">{{ SETTINGS.cacheRead }}</th>
        <th scope="col" :class="[settingsHeadClass, 'text-right']">{{ SETTINGS.highestTemperature }}</th>
        <th scope="col" :class="settingsHeadClass">{{ SETTINGS.fromHead }}</th>
        <th scope="col" :class="settingsHeadClass">{{ SETTINGS.usedByHead }}</th>
        <th v-if="editable" scope="col" :class="settingsHeadClass"><span class="sr-only">{{ SETTINGS.actions }}</span></th>
      </tr>
    </thead>
    <tbody>
      <tr v-for="model in models" :key="model.model" class="border-t border-line" :class="model.off ? 'text-muted' : ''">
        <td :class="[settingsCellClass, '[overflow-wrap:anywhere]']">
          <ModelName :model="model" />
        </td>
        <td :class="[settingsCellClass, 'font-mono text-[13px]']">{{ model.provider ?? SETTINGS.unknownProvider }}</td>
        <td :class="[settingsCellClass, 'text-right tabular-nums']">{{ priced(model, 'input') }}</td>
        <td :class="[settingsCellClass, 'text-right tabular-nums']">{{ priced(model, 'output') }}</td>
        <td :class="[settingsCellClass, 'text-right tabular-nums']">{{ priced(model, 'cache_read') }}</td>
        <td :class="[settingsCellClass, 'text-right tabular-nums']">{{ highestText(model) }}</td>
        <td :class="settingsCellClass"><span :class="modelChip(model)">{{ modelSource(model) }}</span></td>
        <td :class="settingsCellClass">{{ usedByWords(model.used_by) }}</td>
        <td v-if="editable" :class="[settingsCellClass, 'text-right']">
          <span class="inline-flex flex-wrap justify-end gap-1.5">
            <ModelActions :model="model" @on="emit('on', model)" @edit="emit('edit', model)" @remove="emit('remove', model)" @back="emit('back', model)" />
          </span>
        </td>
      </tr>
    </tbody>
  </table>
  <ul role="list" class="m-0 flex list-none flex-col p-0 lg:hidden">
    <li v-for="model in models" :key="model.model" class="flex min-w-0 flex-col gap-1 border-t border-line py-2.5" :class="model.off ? 'text-muted' : ''">
      <span class="[overflow-wrap:anywhere]">
        <ModelName :model="model" />
      </span>
      <span class="text-muted [overflow-wrap:anywhere]">{{ model.provider ?? SETTINGS.unknownProvider }} · {{ priceLine(model) }} · {{ SETTINGS.highestTemperature }} {{ highestText(model) }} · {{ usedByLine(model.used_by) }}</span>
      <span class="flex flex-wrap items-center gap-2">
        <span :class="modelChip(model)">{{ modelSource(model) }}</span>
        <ModelActions v-if="editable" :model="model" @on="emit('on', model)" @edit="emit('edit', model)" @remove="emit('remove', model)" @back="emit('back', model)" />
      </span>
    </li>
  </ul>
</template>

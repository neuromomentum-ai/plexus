<script setup lang="ts">
import { providerModelsWords, SETTINGS } from '../settings/page'
import type { CatalogEntry, ProviderStatus } from '../types'
import { settingsCellClass, settingsHeadClass } from '../style'

/** The providers of Settings and whether each has a key, drawn with no element around them. */
defineProps<{ providers: ProviderStatus[]; models: CatalogEntry[] }>()
</script>

<template>
  <!-- From md, a table; narrower, a line for each provider. -->
  <table class="w-full border-collapse text-left max-md:hidden">
    <thead>
      <tr>
        <th scope="col" :class="settingsHeadClass">{{ SETTINGS.providerHead }}</th>
        <th scope="col" :class="settingsHeadClass">{{ SETTINGS.keyHead }}</th>
        <th scope="col" :class="settingsHeadClass">{{ SETTINGS.modelsInCatalog }}</th>
        <th scope="col" :class="settingsHeadClass"><span class="sr-only">{{ SETTINGS.defaultProvider }}</span></th>
      </tr>
    </thead>
    <tbody>
      <tr v-for="provider in providers" :key="provider.name" class="border-t border-line">
        <td :class="[settingsCellClass, 'font-mono text-[13px] font-semibold [overflow-wrap:anywhere]']">{{ provider.name }}</td>
        <td :class="settingsCellClass">
          <span class="font-semibold" :class="provider.set ? 'text-pass-ink' : 'text-fail-ink'">{{ provider.set ? SETTINGS.set : SETTINGS.notSet }}</span>
          <template v-if="provider.set && provider.last4 !== null">{{ ' ' }}<span class="font-mono text-[13px] text-muted">…{{ provider.last4 }}</span></template>
        </td>
        <td :class="settingsCellClass">{{ providerModelsWords(provider, models) }}</td>
        <td :class="[settingsCellClass, 'text-muted']">{{ provider.default ? SETTINGS.defaultProvider : '' }}</td>
      </tr>
    </tbody>
  </table>
  <ul role="list" class="m-0 flex list-none flex-col gap-1.5 p-0 md:hidden">
    <li v-for="provider in providers" :key="provider.name" class="[overflow-wrap:anywhere]">
      <span class="font-mono text-[13px] font-semibold">{{ provider.name }}</span> · key
      <span class="font-semibold" :class="provider.set ? 'text-pass-ink' : 'text-fail-ink'">{{ (provider.set ? SETTINGS.set : SETTINGS.notSet).toLowerCase() }}</span>
      <template v-if="provider.set && provider.last4 !== null">{{ ' ' }}<span class="font-mono text-[13px] text-muted">…{{ provider.last4 }}</span></template>
      <template v-if="provider.default"><span class="text-muted"> · {{ SETTINGS.defaultProvider.toLowerCase() }}</span></template>
    </li>
  </ul>
</template>

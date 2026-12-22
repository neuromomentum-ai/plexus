<script setup lang="ts">
import { CASES, hasCasePage } from '../cases/page'
import { caseChecks, caseCounts, casePhone, caseSaid } from '../cases/words'
import { keepsFocus } from '../rows'
import type { CaseData } from '../types'
import { looseCellClass, monoNameClass } from '../style'

/**
 * A set's cases: a table of id, group, what is said, checks and examples, and under 640 px a list. `labelledby` names
 * the heading. `slug` links each id to its case's page; without it the ids are plain. A case named `new` is never a
 * link: its address is the form of a new case.
 */
defineProps<{ cases: CaseData[]; labelledby: string; slug?: string }>()

</script>

<template>
  <div v-bind="keepsFocus" role="group" :aria-labelledby="labelledby">
    <table :aria-labelledby="labelledby" class="w-full border-collapse text-left max-sm:hidden">
      <thead>
        <tr class="text-muted">
          <th scope="col" :class="[looseCellClass, 'w-[18%] py-1.5 font-medium']">{{ CASES.caseColumn }}</th>
          <th scope="col" :class="[looseCellClass, 'w-[13%] py-1.5 font-medium']">{{ CASES.group }}</th>
          <th scope="col" :class="[looseCellClass, 'py-1.5 font-medium']">{{ CASES.saidColumn }}</th>
          <th scope="col" :class="[looseCellClass, 'w-[22%] py-1.5 font-medium']">{{ CASES.checksColumn }}</th>
          <th scope="col" :class="[looseCellClass, 'w-[11%] py-1.5 font-medium whitespace-nowrap']">{{ CASES.examplesColumn }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="(one, at) in cases" :key="at" class="border-t border-line">
          <td :class="looseCellClass">
            <RouterLink v-if="slug !== undefined && hasCasePage(one.id)" :to="{ name: 'case', params: { slug, id: one.id } }" :class="[monoNameClass, 'text-ink']">{{ one.id }}</RouterLink>
            <span v-else :class="monoNameClass">{{ one.id }}</span>
          </td>
          <td :class="looseCellClass">{{ one.group }}</td>
          <td :class="looseCellClass">{{ caseSaid(one) }}</td>
          <td :class="looseCellClass">{{ caseChecks(one) }}</td>
          <td :class="looseCellClass">{{ caseCounts(one) }}</td>
        </tr>
      </tbody>
    </table>
    <ul :aria-labelledby="labelledby" role="list" class="m-0 flex list-none flex-col p-0 sm:hidden">
      <li v-for="(one, at) in cases" :key="at" class="flex min-w-0 flex-col py-3 [overflow-wrap:anywhere] not-first:border-t not-first:border-line">
        <RouterLink v-if="slug !== undefined && hasCasePage(one.id)" :to="{ name: 'case', params: { slug, id: one.id } }" :class="[monoNameClass, 'self-start text-ink']">{{ one.id }}</RouterLink>
        <span v-else :class="monoNameClass">{{ one.id }}</span>
        <span class="text-muted">{{ casePhone(one) }}</span>
      </li>
    </ul>
  </div>
</template>

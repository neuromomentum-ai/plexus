<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import PageState from '../components/PageState.vue'
import { CONVERSATIONS, emptyListSentence, filterQuery, flowOfUnreadList, listFilters, pageQuery, threadsPath } from '../conversations/page'
import { keyShown, listBegan, listLast, OLDER_CONVERSATIONS, quoted, rowMeta } from '../conversations/words'
import { flowPageTitle } from '../navigation'
import { useResource } from '../resource'
import type { FlowShown, ThreadsAnswer } from '../types'

/**
 * A flow's conversations, I2, at `/flows/:slug/conversations`: each thread of the flow, newest first by its last turn,
 * fifty to a page. The filters (its key, only those with a refused turn, from and to) and the page are kept in the address
 * (`?key=&refused=1&from=&to=&page=`), so a reload or a shared link shows the same list; a value the API refuses is said
 * in its own sentence. A table that is a list under 640 px, and "Older conversations" below.
 */
const props = defineProps<{ slug: string }>()

const route = useRoute()
const router = useRouter()
const ids = useId()

// Leaving for a conversation changes the address too; the list is not read again for that.
let last: string | null = null
const filters = computed(() => listFilters(route.query))
const path = computed(() => {
  if (route.name === 'conversations') {
    last = threadsPath(props.slug, filters.value)
  }

  return last
})

const { data, state, message } = useResource<ThreadsAnswer>(() => path.value)
// The list names the flow; its own answer, which reads far more, is read for the name only when the list could not be.
const { data: flow } = useResource<FlowShown>(() => flowOfUnreadList(props.slug, state.value))
const name = computed(() => data.value?.flow.name ?? flow.value?.flow.name ?? props.slug)

// The title names the flow as the heading does, once it is read; the router titled the page by its slug before that.
watch([name, () => route.fullPath], () => {
  if (route.name === 'conversations') {
    document.title = flowPageTitle('conversations', name.value)
  }
})

const key = ref('')
const refused = ref(false)
const from = ref('')
const to = ref('')

watch(
  filters,
  (now) => {
    key.value = now.key
    refused.value = now.refused === '1'
    from.value = now.from
    to.value = now.to
  },
  { immediate: true },
)

/** Empties the form: "Clear" leads to the list with no filter, and an address that has none already is not left. */
function clear(): void {
  key.value = ''
  refused.value = false
  from.value = ''
  to.value = ''
}

function show(): void {
  void router.push({ name: 'conversations', params: { slug: props.slug }, query: filterQuery({ key: key.value, refused: refused.value, from: from.value, to: to.value }) })
}

const pageTo = (page: number) => ({ name: 'conversations', params: { slug: props.slug }, query: pageQuery(filters.value, page) })
const newer = computed(() => (data.value && data.value.page > 1 ? pageTo(Math.min(data.value.page - 1, data.value.pages)) : null))
const older = computed(() => (data.value && data.value.page < data.value.pages ? pageTo(data.value.page + 1) : null))

const control = 'box-border h-9 rounded-lg border border-solid border-line-strong bg-surface px-2.5 text-ink'
const cellClass = 'px-3 py-[9px] align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0'
const keyClass = 'font-mono text-[13px] font-medium text-ink'
</script>

<template>
  <!-- The page keeps to I2's measure (1120 px) from the frame's left edge. -->
  <div class="flex w-full max-w-[1120px] min-w-0 flex-col gap-5">
    <div class="flex flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
        <RouterLink to="/flows" class="text-muted no-underline">Flows</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <RouterLink :to="{ name: 'versions', params: { slug } }" class="min-w-0 text-muted no-underline [overflow-wrap:anywhere]">{{ name }}</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <span class="text-ink">{{ CONVERSATIONS.breadcrumb }}</span>
      </nav>
      <h1 class="m-0 text-2xl font-bold leading-8 [overflow-wrap:anywhere]">{{ CONVERSATIONS.pageHeading(name) }}</h1>
      <p class="m-0 max-w-[80ch] text-muted">{{ CONVERSATIONS.lead }}</p>
    </div>

    <section :aria-labelledby="`${ids}-list`" class="flex min-w-0 flex-col gap-3 rounded-xl border border-line bg-surface px-6 py-5 max-sm:px-4">
      <form class="flex flex-wrap items-end gap-3" @submit.prevent="show">
        <div class="flex min-w-0 flex-col gap-1 max-sm:w-full">
          <label :for="`${ids}-key`" class="font-semibold">{{ CONVERSATIONS.thread }}</label>
          <input :id="`${ids}-key`" v-model="key" type="text" :placeholder="CONVERSATIONS.keyHint" :class="[control, 'w-[220px] max-w-full font-mono text-[13px] max-sm:w-full']" />
        </div>
        <label class="flex min-h-9 items-center gap-2">
          <input v-model="refused" type="checkbox" class="m-0 h-4 w-4 accent-ink" />
          {{ CONVERSATIONS.refusedOnly }}
        </label>
        <div class="flex min-w-0 flex-col gap-1">
          <label :for="`${ids}-from`" class="font-semibold">{{ CONVERSATIONS.from }}</label>
          <input :id="`${ids}-from`" v-model="from" type="date" :class="control" />
        </div>
        <div class="flex min-w-0 flex-col gap-1">
          <label :for="`${ids}-to`" class="font-semibold">{{ CONVERSATIONS.to }}</label>
          <input :id="`${ids}-to`" v-model="to" type="date" :class="control" />
        </div>
        <div class="flex gap-2">
          <button type="submit" class="primary-action h-9 px-4">{{ CONVERSATIONS.show }}</button>
          <RouterLink
            :to="{ name: 'conversations', params: { slug } }"
            class="box-border flex h-9 items-center rounded-lg border border-solid border-line-strong px-3 font-medium text-ink no-underline"
            @click="clear"
          >
            {{ CONVERSATIONS.clear }}
          </RouterLink>
        </div>
      </form>

      <!-- The list's heading stands while it is read, so the section is always named. -->
      <h2 :id="`${ids}-list`" class="m-0 text-base font-semibold leading-6">{{ data && state === 'ready' ? CONVERSATIONS.counted(data.total) : CONVERSATIONS.listHeading }}</h2>
      <PageState :state="state" :message="message">
        <template v-if="data">
          <p v-if="data.threads.length === 0" class="m-0 text-muted">{{ emptyListSentence(filters, data.total) }}</p>
          <template v-else>
            <div class="max-sm:hidden">
              <table :aria-labelledby="`${ids}-list`" class="w-full border-collapse text-left">
                <thead>
                  <tr class="text-muted">
                    <th scope="col" :class="[cellClass, 'w-[16%] py-1.5 font-medium']">{{ CONVERSATIONS.thread }}</th>
                    <th scope="col" :class="[cellClass, 'w-[17%] py-1.5 font-medium']">{{ CONVERSATIONS.began }}</th>
                    <th scope="col" :class="[cellClass, 'w-[12%] py-1.5 font-medium']">{{ CONVERSATIONS.last }}</th>
                    <th scope="col" :class="[cellClass, 'w-[8%] py-1.5 text-right font-medium']">{{ CONVERSATIONS.turns }}</th>
                    <th scope="col" :class="[cellClass, 'w-[9%] py-1.5 text-right font-medium']">{{ CONVERSATIONS.refused }}</th>
                    <th scope="col" :class="[cellClass, 'py-1.5 font-medium']">{{ CONVERSATIONS.said }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="row in data.threads" :key="row.id" class="border-t border-line">
                    <td :class="cellClass">
                      <RouterLink :to="{ name: 'conversation', params: { id: row.id } }" :class="keyClass">{{ keyShown(row.key, row.id) }}</RouterLink>
                    </td>
                    <td :class="cellClass">{{ listBegan(row.began) }}</td>
                    <td :class="cellClass">{{ listLast(row) }}</td>
                    <td :class="[cellClass, 'text-right']">{{ row.turns.toLocaleString('en-US') }}</td>
                    <td :class="[cellClass, 'text-right']">{{ row.refused.toLocaleString('en-US') }}</td>
                    <td :class="[cellClass, 'text-muted']">{{ row.last_said ?? '' }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
            <ul :aria-labelledby="`${ids}-list`" role="list" class="m-0 flex list-none flex-col p-0 sm:hidden">
              <li v-for="row in data.threads" :key="row.id" class="flex min-w-0 flex-col gap-0.5 py-3 [overflow-wrap:anywhere] not-first:border-t not-first:border-line">
                <RouterLink :to="{ name: 'conversation', params: { id: row.id } }" :class="[keyClass, 'self-start']">{{ keyShown(row.key, row.id) }}</RouterLink>
                <span class="text-muted">{{ rowMeta(row) }}</span>
                <span v-if="row.last_said">{{ quoted(row.last_said) }}</span>
              </li>
            </ul>
          </template>

          <nav v-if="newer || older" :aria-label="CONVERSATIONS.pages" class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <RouterLink v-if="newer" :to="newer" class="text-ink underline">{{ CONVERSATIONS.newer }}</RouterLink>
            <RouterLink v-if="older" :to="older" class="text-ink underline">{{ OLDER_CONVERSATIONS }}</RouterLink>
          </nav>
        </template>
      </PageState>
    </section>
  </div>
</template>

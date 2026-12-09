<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { config } from './config'
import { frameOf, markOf } from './navigation'

const route = useRoute()

// The way back to a place of the host's own, when its config names one: an ordinary link out of the dashboard, not a
// page of it. It is drawn twice and shown once: on a phone beside the brand, wider at the head's far end after the
// sections, so that at each width the one shown stands in the order a keyboard reaches it.
const back = config().back

// Every page shares one fluid frame, bounded at 1760 px, with a gutter at each side. A route whose meta asks for it
// (the canvas) takes the whole window with no gutter: the page lays out its own bar and columns from edge to edge, and
// from 1024 px (Tailwind's `lg`) the document is exactly the window's height and does not scroll; the page's columns
// scroll on their own. Narrower, the document scrolls down as every page's does.
const full = computed(() => frameOf(route.meta) === 'full')

const sections = [
  { to: '/flows', label: 'Flows' },
  { to: '/runs', label: 'Runs' },
  { to: '/evaluations', label: 'Evaluations' },
  { to: '/skills', label: 'Skills' },
  { to: '/knowledge', label: 'Knowledge' },
  { to: '/components', label: 'Components' },
  { to: '/settings', label: 'Settings' },
]

/**
 * The section a page belongs to is marked on its own page and on every page under it (a run, a skill, a version's
 * canvas, a flow's conversation), with one underline: as the current page on its own, as the current place under it.
 */
const marked = (to: string) => markOf(route.path, to)
</script>

<template>
  <div class="flex min-h-screen flex-col bg-ground text-ink" :class="{ 'lg:h-dvh lg:min-h-0': full }">
    <!-- The header's content stands in the page's frame, with its gutter, so the brand lines up with the page. -->
    <header class="flex-none border-b border-line bg-surface">
      <!-- Under 640 px the brand has a row of its own and the seven sections wrap beneath it as the width allows (two rows at 375 px, as J4 draws them); wider, they share one row. -->
      <div
        class="mx-auto flex w-full flex-col px-gutter sm:min-h-14 sm:flex-row sm:flex-wrap sm:items-center sm:gap-x-5 md:gap-x-7"
        :class="full ? 'lg:px-5' : 'max-w-frame'"
      >
        <!-- On a phone the brand and the way back share the first row; wider, this row is not a box of its own. -->
        <div class="flex items-center justify-between gap-4 sm:contents">
          <!-- A custom link: the navigation item below is the current page, and the brand must not claim it too. -->
          <RouterLink v-slot="{ href, navigate }" to="/" custom>
            <a :href="href" class="flex flex-none items-center gap-2 self-start py-3 text-[17px] font-bold text-ink no-underline sm:self-auto sm:py-0" @click="navigate">
            <svg
              aria-hidden="true"
              width="22"
              height="22"
              viewBox="0 0 22 22"
              class="fill-none stroke-accent stroke-2 [stroke-linecap:round]"
            >
              <path d="M3 11h5M8 11c4 0 3 -7 7 -7h4M8 11c4 0 3 7 7 7h4M8 11h11" />
            </svg>
            <span>Plexus</span>
            </a>
          </RouterLink>
          <a v-if="back" :href="back.url" class="flex min-h-12 min-w-0 items-center gap-1.5 text-muted no-underline hover:text-ink sm:hidden">
            <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]">
              <path d="M6.5 3.5 2 8l4.5 4.5M2 8h12" />
            </svg>
            <span class="min-w-0 [overflow-wrap:anywhere]">{{ back.label }}</span>
          </a>
        </div>
        <nav aria-label="Sections" class="-mx-2 flex flex-wrap gap-x-0.5 sm:mx-0 sm:gap-1 sm:self-stretch">
          <RouterLink v-for="item in sections" :key="item.to" v-slot="{ href, navigate }" :to="item.to" custom>
            <a
              :href="href"
              :aria-current="marked(item.to)"
              class="flex min-h-11 items-center px-2 no-underline sm:min-h-12 md:px-3"
              :class="marked(item.to) ? 'font-semibold text-ink shadow-[inset_0_-2px_0_var(--color-accent)]' : 'text-muted'"
              @click="navigate"
            >
              {{ item.label }}
            </a>
          </RouterLink>
        </nav>
        <a v-if="back" :href="back.url" class="hidden min-h-12 min-w-0 items-center gap-1.5 text-muted no-underline hover:text-ink sm:ml-auto sm:flex">
          <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]">
            <path d="M6.5 3.5 2 8l4.5 4.5M2 8h12" />
          </svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ back.label }}</span>
        </a>
      </div>
    </header>
    <main
      class="mx-auto flex w-full flex-col"
      :class="full ? 'min-w-0 lg:min-h-0 lg:flex-1' : 'max-w-frame gap-5 px-gutter pb-12 pt-7'"
    >
      <RouterView />
    </main>
  </div>
</template>

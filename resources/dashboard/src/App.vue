<script setup lang="ts">
import { iconClass, monoClass, wrapClass } from './style'
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import WaitMark from './components/WaitMark.vue'
import WaitNotice from './components/WaitNotice.vue'
import { config } from './config'
import { useListed } from './drafts/listing'
import { KEPT } from './drafts/offer'
import { useHeadMenu } from './headMenu'
import { frameOf, markOf } from './navigation'
import { RUN_STATUS } from './runs/names'
import { useWaitCount, useWaitPace } from './runs/waitCount'
import { countLabel } from './runs/waits'
import { figure } from './format'

const route = useRoute()

// The way back to a place of the host's own, when its config names one: an ordinary link out of the dashboard, not a
// page of it nor a section. It stands after the sections: the last row of their panel under the fold, else at the head's
// far end.
const back = config().back

// Every page shares one fluid frame, bounded at 1760 px, with a gutter at each side. A route whose meta asks for it
// (the canvas) takes the whole window with no gutter: the page lays out its own bar and columns from edge to edge, and
// from 1024 px (Tailwind's `lg`) the document is exactly the window's height and does not scroll; the page's columns
// scroll on their own. Narrower, the document scrolls down as every page's does.
const full = computed(() => frameOf(route.meta) === 'full')

const sections = [
  { to: '/flows', label: 'Flows' },
  { to: '/runs', label: 'Runs' },
  { to: '/schedules', label: 'Schedules' },
  { to: '/triggers', label: 'Triggers' },
  { to: '/evaluations', label: 'Evaluations' },
  { to: '/skills', label: 'Skills' },
  { to: '/knowledge', label: 'Knowledge' },
  { to: '/components', label: 'Components' },
  { to: '/settings', label: 'Settings' },
]

/**
 * The section a page belongs to is marked on its own page and on every page under it (a run, a skill, a version's
 * canvas, a flow's conversation), with one line of the accent: as the current page on its own, as the current place under it.
 */
const marked = (to: string) => markOf(route.path, to)

// Under the fold (`--breakpoint-head` in styles.css) the sections are a panel the head's button unfolds. A closed panel
// keeps no focus: it goes to the button, which from the fold up is not displayed and so takes none.
const { open, toggle, close, onKeydown } = useHeadMenu(route)
const menuButton = ref<HTMLButtonElement | null>(null)
const panel = ref<HTMLElement | null>(null)

function handFocus(): void {
  if (!open.value && panel.value?.contains(document.activeElement)) {
    menuButton.value?.focus()
    // The browser scrolls the closing panel to that link: it goes back, so the next opening starts from the first one.
    panel.value.firstElementChild?.scrollTo(0, 0)
  }
}

watch(open, handFocus)

/** Where the width hides the closed panel or the button's row, with what held the focus there, the other of the two takes it. */
function handOver({ target, relatedTarget }: FocusEvent): void {
  if (relatedTarget !== null) {
    return
  }

  if (panel.value?.contains(target as Node)) {
    if (!open.value) {
      menuButton.value?.focus({ preventScroll: true })
    }
  } else if ((target as Element).getClientRects().length === 0) {
    panel.value?.querySelector('a')?.focus({ preventScroll: true })
  }
}

/**
 * Closes the menu at the press of a link that the router takes: one with Ctrl or Cmd opens a tab and leaves the menu as it is.
 * A link of the menu gives the button for the focus: Safari gives a pressed link none, so there is none to hand on.
 */
function choose(event: MouseEvent, button?: HTMLElement | null): void {
  if (event.defaultPrevented) {
    close()
    button?.focus()
  }
}

// How many runs wait for a person, read at each page opened and every 30 seconds, and the waits to tell of: a run's own
// page shows what it waits for, so a wait is not told of there, nor once that page has been opened.
const { count, fresh, refresh, seen, lookAt } = useWaitCount()
useWaitPace()
watch(() => (route.name === 'run' ? Number(route.params.id) : null), lookAt, { immediate: true })
watch(() => route.path, () => void refresh(), { immediate: true })

// The drafts kept in this browser: their mark stands after the sections while there are any.
const drafts = useListed()

/** A link that counts goes with the last of what it counts: what stands beside it takes the focus it had. */
function handsOnAtNone(number: () => number | null, links: () => (Element | null | undefined)[], beside: (link: Element) => Element | null | undefined): void {
  watch(number, async (now) => {
    const link = document.activeElement

    if (now || link === null || !links().includes(link)) {
      return
    }

    const next = beside(link)
    await nextTick()

    if (next instanceof HTMLElement) {
      next.focus({ preventScroll: true })
    }
  })
}

// The count stands beside Runs and, under the fold while the sections are folded, beside the button: one of the two is shown.
const countLink = ref<HTMLElement[]>([])
const rowCountLink = ref<HTMLElement | null>(null)
handsOnAtNone(
  () => count.value,
  () => [countLink.value[0], rowCountLink.value],
  (link) => (link === rowCountLink.value ? menuButton.value : link.previousElementSibling),
)

// The mark follows the sections: the last of them takes its focus.
const draftsLink = ref<HTMLElement | null>(null)
handsOnAtNone(
  () => drafts.value.length,
  () => [draftsLink.value],
  (link) => [...(link.previousElementSibling?.querySelectorAll('a') ?? [])].at(-1),
)

// The pill of a count: warn-toned for the runs that wait, neutral for the drafts, whose words stand in it too.
const pillShape = 'box-border flex items-center justify-center rounded-full border'
const pillClass = `${pillShape} h-[22px] min-w-[22px] gap-1 border-warn-ink bg-wait-tint px-[7px] text-xs font-semibold text-warn-ink`
// Under the fold the drafts' mark is a row of the menu, with no border of its own.
const draftsPillClass = `${pillShape} gap-1.5 border-transparent head:border-line-strong head:px-2.5 head:py-[3px] head:font-medium`

/** What marks the current page or place in the head. */
const currentRowClass = 'font-semibold text-ink shadow-[inset_3px_0_0_var(--color-accent)]'
const currentClass = `${currentRowClass} head:shadow-[inset_0_-2px_0_var(--color-accent)]`
/** The mark of the unsaved edits takes no line under it in the head, being a pill there. */
const currentDraftsClass = `${currentRowClass} head:shadow-none`
</script>

<template>
  <div class="flex min-h-screen flex-col bg-ground text-ink" :class="{ 'lg:h-dvh lg:min-h-0': full }">
    <!-- The header's content stands in the page's frame, with its gutter, so the brand lines up with the page. -->
    <header class="head-menu flex-none border-b border-line bg-surface" :class="{ 'is-open': open }" @keydown="onKeydown($event, menuButton)" @focusout="handOver">
      <!-- Under the fold the brand and the button share a row, and the sections unfold beneath it; wider, all stand in one. -->
      <div
        class="mx-auto flex w-full flex-col px-gutter head:min-h-14 head:flex-row head:flex-wrap head:items-center head:gap-x-7"
        :class="full ? 'lg:px-5' : 'max-w-frame'"
      >
        <!-- From the fold up this row is not a box of its own. -->
        <div class="flex min-h-12 items-center justify-between gap-3 head:contents">
          <!-- A custom link: the navigation item below is the current page, and the brand must not claim it too. -->
          <RouterLink v-slot="{ href, navigate }" to="/" custom>
            <a :href="href" class="flex min-h-12 flex-none items-center gap-2 text-[17px] font-bold text-ink no-underline max-head:-ml-1.5 max-head:px-1.5 max-head:-outline-offset-2" @click="navigate($event); choose($event)">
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
          <div class="flex flex-none items-center gap-1.5 head:hidden">
            <RouterLink v-if="count" v-slot="{ href, navigate }" :to="{ name: 'runs', query: { status: RUN_STATUS.waiting } }" custom>
              <a ref="rowCountLink" :href="href" :aria-label="countLabel(count)" class="flex min-h-11 items-center px-1 no-underline outline-offset-0" :class="{ invisible: open }" @click="navigate">
                <span class="head-count" :class="pillClass"><WaitMark :size="14" />{{ figure(count) }}</span>
              </a>
            </RouterLink>
            <!-- Pressed over more than 44 px of height; the box is what is seen. -->
            <button
              ref="menuButton"
              type="button"
              :aria-expanded="open"
              aria-controls="head-sections"
              class="relative box-border flex h-9 flex-none cursor-pointer items-center gap-2 rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink after:absolute after:inset-x-0 after:-inset-y-[5px]"
              @click="toggle"
            >
              <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="head-lines flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round]">
                <line x1="2.5" y1="4" x2="13.5" y2="4" class="origin-center [transform-box:fill-box]" :class="{ 'translate-y-[4px] rotate-45': open }" />
                <line x1="2.5" y1="8" x2="13.5" y2="8" :class="{ 'opacity-0': open }" />
                <line x1="2.5" y1="12" x2="13.5" y2="12" class="origin-center [transform-box:fill-box]" :class="{ '-translate-y-[4px] -rotate-45': open }" />
              </svg>
              Menu
            </button>
          </div>
        </div>
        <!-- The panel grows from a row of no height to one of the sections' own; from the fold up neither box is there. -->
        <div ref="panel" class="head-panel -mx-gutter grid head:contents" :class="open ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]'" @focusin="handFocus">
          <div class="head-rows min-h-0 overflow-hidden head:contents" :class="{ 'max-head:invisible': !open }">
            <nav id="head-sections" aria-label="Sections" class="flex max-head:flex-col max-head:border-t max-head:border-line max-head:pb-2 head:flex-wrap head:self-stretch xl:gap-1">
              <!-- In the panel a section is pressed over its whole row, and its ring goes round it: Runs' too, round the count beside it. -->
              <div v-for="(item, at) in sections" :key="item.to" class="flex max-head:relative" :style="{ '--row': at + 1 }">
                <RouterLink v-slot="{ href, navigate }" :to="item.to" custom>
                  <a
                    :href="href"
                    :aria-current="marked(item.to)"
                    class="flex min-h-11 items-center no-underline max-head:pl-gutter max-head:-outline-offset-2 head:min-h-12"
                    :class="[
                      marked(item.to) ? currentClass : 'text-muted',
                      item.to === '/runs' && count ? 'pr-1.5 max-head:after:absolute max-head:after:inset-0 max-head:after:-outline-offset-2 max-head:after:outline-ink max-head:focus-visible:outline-none max-head:focus-visible:after:outline-2 head:pl-2 xl:pl-2.5' : 'max-head:grow max-head:pr-gutter head:px-2 xl:px-2.5',
                    ]"
                    @click="navigate($event); choose($event, menuButton)"
                  >
                    {{ item.label }}
                  </a>
                </RouterLink>
                <!-- Pressed over the whole height of the head's links; the pill is what is seen. -->
                <RouterLink v-if="item.to === '/runs' && count" v-slot="{ href, navigate }" :to="{ name: 'runs', query: { status: RUN_STATUS.waiting } }" custom>
                  <a
                    ref="countLink"
                    :href="href"
                    :aria-label="countLabel(count)"
                    class="flex min-h-11 items-center pl-0.5 pr-1.5 no-underline max-head:relative max-head:-outline-offset-2 head:min-h-12"
                    @click="navigate($event); choose($event, menuButton)"
                  >
                    <span :class="pillClass">{{ figure(count) }}</span>
                  </a>
                </RouterLink>
              </div>
            </nav>
            <RouterLink v-if="drafts.length" v-slot="{ href, navigate }" to="/unsaved" custom>
              <a
                ref="draftsLink"
                :href="href"
                :aria-current="marked('/unsaved')"
                :style="{ '--row': sections.length + 1 }"
                class="flex min-h-11 items-center no-underline max-head:border-t max-head:border-line max-head:px-gutter max-head:-outline-offset-2 head:ml-auto head:min-h-12"
                :class="marked('/unsaved') ? currentDraftsClass : 'text-muted head:text-ink'"
                @click="navigate($event); choose($event, menuButton)"
              >
                <span :class="draftsPillClass">{{ KEPT.head }} <span :class="monoClass">{{ figure(drafts.length) }}</span></span>
              </a>
            </RouterLink>
            <a
              v-if="back"
              :href="back.url"
              :style="{ '--row': sections.length + (drafts.length ? 2 : 1) }"
              class="flex min-h-[45px] min-w-0 items-center gap-1.5 text-muted no-underline hover:text-ink max-head:border-t max-head:border-line max-head:px-gutter max-head:-outline-offset-2 head:min-h-12"
              :class="{ 'head:ml-auto': !drafts.length }"
            >
              <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" :class="iconClass">
                <path d="M6.5 3.5 2 8l4.5 4.5M2 8h12" />
              </svg>
              <span :class="wrapClass">{{ back.label }}</span>
            </a>
          </div>
        </div>
      </div>
    </header>
    <main
      class="mx-auto flex w-full flex-col"
      :class="full ? 'min-w-0 lg:min-h-0 lg:flex-1' : 'max-w-frame gap-5 px-gutter pb-12 pt-7'"
    >
      <RouterView />
    </main>
    <!-- At the left on the canvas, whose panel of the chosen node is the column at the right. -->
    <WaitNotice :waits="fresh" :left="full" @seen="seen" />
  </div>
</template>

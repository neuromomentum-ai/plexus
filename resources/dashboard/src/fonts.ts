import { onBeforeUnmount, onMounted } from 'vue'

/** Calls `then` each time web fonts have loaded, until the component is gone: a text is first laid out in another face. */
export function onFontsLoaded(then: () => void): void {
  const fonts = typeof document === 'undefined' ? undefined : document.fonts

  onMounted(() => fonts?.addEventListener('loadingdone', then))
  onBeforeUnmount(() => fonts?.removeEventListener('loadingdone', then))
}

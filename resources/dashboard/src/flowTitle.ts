import { watch, type Ref } from 'vue'
import { useRoute } from 'vue-router'
import { flowPageTitle } from './navigation'

/**
 * Titles a flow's own page by the flow's name, as its heading does, once the name is read, and again after the router
 * titles another address of the page by the slug; never once the page is left.
 */
export function useFlowTitle(page: Parameters<typeof flowPageTitle>[0], name: Ref<string>): void {
  const route = useRoute()

  watch([name, () => route.fullPath], () => {
    if (route.name === page) {
      document.title = flowPageTitle(page, name.value)
    }
  })
}

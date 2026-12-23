import { ref } from 'vue'
import type DialogFoot from './DialogFoot.vue'

/** The ref a dialog binds to its DialogFoot, and a read of the foot's cancel button, the control a dialog gives its focus to. */
export function useDialogFoot() {
  const foot = ref<InstanceType<typeof DialogFoot> | null>(null)
  const cancelButton = (): HTMLButtonElement | null => foot.value?.button ?? null
  return { foot, cancelButton }
}

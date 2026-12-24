import { describe, expect, it, vi } from 'vitest'
import { h, nextTick, ref } from 'vue'
import { useDialogRun } from './dialogRun'
import DialogAlert from './DialogAlert.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

/** Mounts a dialog body that draws the run's alert, and gives back the run, the fake modal and what it left. */
function mounted() {
  const modal = { busy: ref(false), leave: vi.fn() }
  let run!: ReturnType<typeof useDialogRun>
  const { root } = mount({
    setup() {
      run = useDialogRun(modal)

      return () => (run.alert.value === null ? h('i') : h(DialogAlert, { ref: run.alertBox }, () => run.alert.value))
    },
  })

  return { modal, run, root }
}

describe('useDialogRun', () => {
  // Fails without: a refused request leaves the dialog busy, or its sentence is not drawn and given the focus.
  it('says the alert of a refused request, frees the dialog and focuses the alert', async () => {
    const { modal, run, root } = mounted()
    const done = vi.fn()

    await run.run(async () => ({ done: false, alert: 'Not allowed.' }), done)
    await nextTick()

    expect(run.alert.value).toBe('Not allowed.')
    expect(modal.busy.value).toBe(false)
    expect(modal.leave).not.toHaveBeenCalled()
    expect(done).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(root.querySelector('[role="alert"]'))
  })

  // Fails without: a finished request does not close the dialog without a focus given back, or does not tell the caller.
  it('closes the dialog and tells the caller when the request is done', async () => {
    const { modal, run } = mounted()
    const done = vi.fn()

    await run.run(async () => ({ done: true, alert: null }), done)

    expect(modal.leave).toHaveBeenCalledTimes(1)
    expect(done).toHaveBeenCalledTimes(1)
    expect(modal.busy.value).toBe(false)
  })

  // Fails without: a second press while a request is in flight sends the request again.
  it('sends nothing while the dialog is busy, and holds it busy until the answer', async () => {
    const { modal, run } = mounted()
    const send = vi.fn(async () => ({ done: false, alert: null }))
    let answer!: (value: { done: boolean; alert: string | null }) => void
    const first = run.run(() => new Promise((resolve) => { answer = resolve }), vi.fn())

    expect(modal.busy.value).toBe(true)
    await run.run(send, vi.fn())
    expect(send).not.toHaveBeenCalled()

    answer({ done: false, alert: null })
    await first
    expect(modal.busy.value).toBe(false)
  })

  // Fails without: a request that throws leaves the dialog busy for good.
  it('frees the dialog where the request throws', async () => {
    const { modal, run } = mounted()

    await expect(run.run(async () => { throw new Error('broken') }, vi.fn())).rejects.toThrow('broken')

    expect(modal.busy.value).toBe(false)
  })

  // Fails without: an earlier refusal stays on the dialog while the next request runs.
  it('clears the alert when a request starts', async () => {
    const { run } = mounted()
    await run.run(async () => ({ done: false, alert: 'First.' }), vi.fn())
    let seen: string | null = 'unset'

    await run.run(async () => { seen = run.alert.value; return { done: false, alert: null } }, vi.fn())

    expect(seen).toBeNull()
  })
})

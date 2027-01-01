import { createApp, defineComponent, h, ref } from 'vue'
import { describe, expect, it } from 'vitest'
import { invalidOnce, portProblems, reportInvalid } from './faults'

describe('reportInvalid', () => {
  const holder = (bad: ReturnType<typeof ref<boolean>>, said: boolean[]) => {
    const app = createApp(
      defineComponent({
        setup() {
          reportInvalid(() => bad.value === true, (invalid) => said.push(invalid))

          return () => h('div')
        },
      }),
    )

    app.mount(document.createElement('div'))

    return app
  }

  // Fails without: reportInvalid does not exist, or says nothing at once, or says the same thing twice.
  it('says what the source holds at once, and again only when it changes', () => {
    const bad = ref(true)
    const said: boolean[] = []

    holder(bad, said)
    expect(said).toEqual([true])

    bad.value = true
    bad.value = false
    bad.value = false
    expect(said).toEqual([true, false])
  })

  // Fails without: a holder that goes while at fault leaves its page counting it as invalid.
  it('says false when the holder goes while it is at fault, and nothing when it is not', () => {
    const faulty: boolean[] = []
    const fine: boolean[] = []

    holder(ref(true), faulty).unmount()
    holder(ref(false), fine).unmount()

    expect(faulty).toEqual([true, false])
    expect(fine).toEqual([])
  })
})

describe('invalidOnce', () => {
  // Fails without: a state said again is emitted again, so a page is told more than once.
  it('says a state only when it differs from the one said last, and starts from false', () => {
    const said: boolean[] = []
    const say = invalidOnce((invalid) => said.push(invalid))

    say(false)
    say(true)
    say(true)
    say(false)

    expect(said).toEqual([true, false])
  })
})

describe('portProblems', () => {
  // Fails without: the sentences about a port told from those of a setting whose name begins alike.
  it('takes the sentences about a port alone', () => {
    const about = 'the port error is on and leads nowhere'

    expect(portProblems([about, 'the portrait must be a text', 'port must be a number'])).toEqual([about])
  })
})

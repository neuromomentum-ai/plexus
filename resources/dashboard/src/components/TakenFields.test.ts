import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'
import { fieldsFrom, takenLines } from './fields/inputFields'
import TakenFields from './TakenFields.vue'

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

describe('TakenFields', () => {
  // Fails without: a stored version's list shown as JSON, or a group's fields not told from the top's.
  it('says a line a field, a group\'s fields under it, and has nothing to press', async () => {
    const fields = fieldsFrom([
      { name: 'order', type: 'integer', required: true },
      { name: 'tone', type: 'string', one_of: ['warm', 'plain'] },
      { name: 'notice', type: 'group', required: true, fields: [{ name: 'title', type: 'string', required: true }] },
      { name: 'items', type: 'group', list: true, fields: [{ name: 'link', type: 'string' }] },
    ])!
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(TakenFields, { heading: 'Input', lines: takenLines(fields) }) })
    app.mount(root)
    await nextTick()

    const lines = [...root.querySelectorAll('li')].map((line) => line.textContent!.replace(/\s+/g, ' ').trim())

    expect(root.textContent).toContain('Input')
    expect(lines).toEqual([
      'order Whole number, required',
      'tone Text, one of warm, plain',
      'notice Group of fields, required',
      'notice › title Text, required',
      'items List of groups',
      'items › link Text',
    ])
    expect(root.querySelector('button, input, select, textarea, a')).toBeNull()
  })
})

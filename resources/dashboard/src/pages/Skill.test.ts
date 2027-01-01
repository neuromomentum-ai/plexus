import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { AnchorStub, configuredAt, flush, mountsApps, settle, words } from '../testing'
import type { SkillHolder } from '../types'
import Skill from './Skill.vue'

vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const { mount } = mountsApps()

beforeEach(() => configuredAt())

afterEach(() => {
  vi.unstubAllGlobals()
})

const holder = (id: number, same: boolean): SkillHolder => ({ id, number: id, hash: 'd'.repeat(64), state: 'active', flow: { slug: 'news', name: 'The news' }, same })

/** The page of a skill with this text, held by these versions. */
async function opened(instructions: string, versions: SkillHolder[]): Promise<HTMLElement> {
  const skill = { id: 1, name: 'harbour', description: '', origin: 'database', hidden: false, problem: null, saved_at: null, author: null, path: null, instructions, tools: [], versions }
  vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ skill, can: { edit: false } }), { status: 200 })))
  const { root } = mount(defineComponent({ setup: () => () => h(Skill, { name: 'harbour' }) }), { before: (app) => app.component('RouterLink', AnchorStub) })
  await flush()
  await settle()

  return root
}

const section = (root: HTMLElement, heading: string): HTMLElement =>
  [...root.querySelectorAll('h2')].find((one) => words(one) === heading)!.closest('section')!

describe('Skill: the versions that hold it and its text', () => {
  // Fails without: the panel's lead and a row for each version that holds the skill.
  it('lists the versions that hold it', async () => {
    const panel = section(await opened('', [holder(1, true), holder(2, false)]), 'Versions that hold it')

    expect(words(panel.querySelector('p'))).toBe('Each keeps the text it was saved with. Changing the skill changes none of them.')
    expect(panel.querySelectorAll('li')).toHaveLength(2)
  })

  // Fails without: the sentence of none where no version holds the skill.
  it('says that no version holds it', async () => {
    const panel = section(await opened('', []), 'Versions that hold it')

    expect(words(panel)).toContain('No version holds it yet.')
    expect(panel.querySelector('ul')).toBeNull()
  })

  // Fails without: the skill's instructions under their heading.
  it('shows its instructions', async () => {
    const text = section(await opened('Read the tide tables.', []), 'Instructions')

    expect(words(text)).toContain('Read the tide tables.')
  })

  // Fails without: the side of a skill with instructions, which holds its tools and the versions.
  it('shows its tools and the versions beside its instructions', async () => {
    const root = await opened('Read the tide tables.', [holder(1, true)])

    expect(words(section(root, 'Tools it brings'))).toContain('It brings no tool.')
    expect(section(root, 'Versions that hold it').querySelectorAll('li')).toHaveLength(1)
  })
})

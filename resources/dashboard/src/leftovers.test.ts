import { describe, expect, it } from 'vitest'
import editBar from './components/EditBar.vue?raw'
import overrule from './evaluations/overrule.ts?raw'
import canvas from './pages/Canvas.vue?raw'
import versions from './pages/Versions.vue?raw'
import evaluation from './pages/Evaluation.vue?raw'
import evaluations from './pages/Evaluations.vue?raw'
import types from './types.ts?raw'
import nodePanel from './components/NodePanel.vue?raw'

// Fails without: each leftover of the dashboard mended where it stood.
describe('the leftovers of the dashboard, mended where they stood', () => {
  it('has the edit bar take one prop for what an editor may do', () => {
    expect(editBar).not.toMatch(/\b(deletes|duplicates|pastes)\b/)
    expect(editBar).toMatch(/\bedits: boolean/)
  })

  it('has a press left behind on a play heard through one function', () => {
    expect(overrule.slice(overrule.indexOf('PressBehind'), overrule.indexOf('const EMPTY'))).not.toContain('done:')
  })

  it('has a node chosen from the panel emitted as select, and not as go', () => {
    expect(nodePanel).not.toContain("emit('go'")
    expect(nodePanel).not.toMatch(/\bgo: \[/)
    expect(canvas).not.toContain('@go=')
  })

  it('has the canvas forget its edits in one place', () => {
    expect(canvas.match(/giveUp\(\)\s+unsendable\.value = new Map\(\)\s+formEpoch\.value\+\+/g)).toHaveLength(1)
  })

  it('has no page ink the tones of an evaluation itself', () => {
    for (const page of [versions, evaluation, evaluations]) {
      expect(page).not.toContain("'text-pass-ink'")
    }
  })

  it('holds no type nothing reads', () => {
    expect(types).not.toContain('SaveRefusal')
    expect(types).not.toContain('CaseTryAnswer')
  })
})

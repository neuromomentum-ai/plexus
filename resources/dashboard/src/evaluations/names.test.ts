import { describe, expect, it } from 'vitest'
import against from './against.ts?raw'
import compare from '../compare.ts?raw'
import gate from '../gate.ts?raw'
import output from '../output.ts?raw'
import play from '../play.ts?raw'
import { EVALUATION_STATUS, PLAY_MARK, PLAY_RESULT, VERSION_STATE } from './names'

describe('the names of an evaluation', () => {
  // Fails without: each name equal to the word the API sends; an older row holds these words.
  it('names each set by the words the API sends', () => {
    expect(EVALUATION_STATUS).toEqual({ running: 'running', passed: 'passed', failed: 'failed', error: 'error' })
    expect(PLAY_RESULT).toEqual({ pass: 'pass', warn: 'warn', fail: 'fail', error: 'error' })
    expect(PLAY_MARK).toEqual({ passed: 'passed', overruled: 'overruled', error: 'error', judge: 'judge', check: 'check' })
    expect(VERSION_STATE).toEqual({ draft: 'draft', passed: 'passed', active: 'active', retired: 'retired' })
  })

  // Fails without: the replacement made; a word of the four sets compared by hand in a file the inventory attributes.
  it('leaves no word of the four sets compared by hand where the inventory replaced it', () => {
    for (const [name, source] of Object.entries({ gate, compare, play, output, against })) {
      expect(source, name).not.toMatch(/(status|result|mark|state) [!=]== '(running|passed|failed|error|pass|warn|fail|overruled|judge|check|draft|active|retired)'/)
    }
  })
})

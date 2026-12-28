import { expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import DeleteKnowledge from './DeleteKnowledge.vue'
import DeleteSkill from './DeleteSkill.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

// Fails without: the red button of the two deletes of the library, its classes in their order.
it('draws one red button in the question of a skill and in that of a knowledge base', async () => {
  const skill = ref<InstanceType<typeof DeleteSkill> | null>(null)
  const base = ref<InstanceType<typeof DeleteKnowledge> | null>(null)
  const { root } = mount({ render: () => [h(DeleteSkill, { ref: skill }), h(DeleteKnowledge, { ref: base })] })
  await skill.value!.open('refunds', 0)
  await base.value!.open({ kind: 'base', name: 'help', documents: 0, versions: 0, stamp: null })
  await nextTick()
  const red = 'h-8 cursor-pointer rounded-lg border border-solid border-fail bg-fail px-3 font-semibold text-surface'

  expect([...root.querySelectorAll('button[type=submit]')].map((button) => button.className)).toEqual([red, red])
})

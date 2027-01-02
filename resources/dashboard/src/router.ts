import { nextTick } from 'vue'
import { createRouter, createWebHistory, START_LOCATION } from 'vue-router'
import { config } from './config'
import { focusHeading, inPlace, pageTitle, scrollFor } from './navigation'
import Canvas from './pages/Canvas.vue'
import CaseChanges from './pages/CaseChanges.vue'
import CaseForm from './pages/CaseForm.vue'
import CaseSetForm from './pages/CaseSetForm.vue'
import Components from './pages/Components.vue'
import Conversation from './pages/Conversation.vue'
import Evaluation from './pages/Evaluation.vue'
import Evaluations from './pages/Evaluations.vue'
import FencesForm from './pages/FencesForm.vue'
import FlowCases from './pages/FlowCases.vue'
import FlowConversations from './pages/FlowConversations.vue'
import Flows from './pages/Flows.vue'
import Knowledge from './pages/Knowledge.vue'
import KnowledgeBase from './pages/KnowledgeBase.vue'
import KnowledgeBaseForm from './pages/KnowledgeBaseForm.vue'
import KnowledgeDocumentForm from './pages/KnowledgeDocumentForm.vue'
import NotFound from './pages/NotFound.vue'
import Run from './pages/Run.vue'
import Runs from './pages/Runs.vue'
import Schedules from './pages/Schedules.vue'
import Settings from './pages/Settings.vue'
import SettingsChanges from './pages/SettingsChanges.vue'
import SettingsHistory from './pages/SettingsHistory.vue'
import Skill from './pages/Skill.vue'
import SkillForm from './pages/SkillForm.vue'
import Skills from './pages/Skills.vue'
import Tools from './pages/Tools.vue'
import Triggers from './pages/Triggers.vue'
import Unsaved from './pages/Unsaved.vue'
import Versions from './pages/Versions.vue'

export const router = createRouter({
  history: createWebHistory(config().path),
  routes: [
    { path: '/', redirect: '/flows' },
    { path: '/flows', name: 'flows', component: Flows },
    { path: '/flows/:slug/versions', name: 'versions', component: Versions, props: true },
    // A flow's fences and the changes of its settings: pages of the flow, under the Flows section's mark.
    { path: '/flows/:slug/fences', name: 'fences', component: FencesForm, props: true },
    { path: '/flows/:slug/settings-changes', name: 'settings-changes', component: SettingsChanges, props: true },
    // A flow's cases. The form of a new case stands at `new`, before a case's page, as the skills' does: a case named `new`
    // is listed without a link, and the form itself refuses the id. The set's own fields are not under `/cases/`, where a
    // case may be named anything.
    { path: '/flows/:slug/cases', name: 'cases', component: FlowCases, props: true },
    { path: '/flows/:slug/cases/new', name: 'case-new', component: CaseForm, props: true },
    { path: '/flows/:slug/cases/:id', name: 'case', component: CaseForm, props: true },
    { path: '/flows/:slug/case-set', name: 'case-set', component: CaseSetForm, props: true },
    { path: '/flows/:slug/case-changes', name: 'case-changes', component: CaseChanges, props: true },
    // A flow's conversations, and one of them by its thread's id: a page of the flow's, under the Flows section's mark.
    { path: '/flows/:slug/conversations', name: 'conversations', component: FlowConversations, props: true },
    { path: '/conversations/:id', name: 'conversation', component: Conversation, props: true },
    // The canvas takes the whole window (App.vue reads the frame from here).
    { path: '/flows/:slug/versions/:number', name: 'canvas', component: Canvas, props: true, meta: { frame: 'full' } },
    { path: '/runs', name: 'runs', component: Runs },
    { path: '/runs/:id', name: 'run', component: Run, props: true },
    { path: '/schedules', name: 'schedules', component: Schedules },
    { path: '/triggers', name: 'triggers', component: Triggers },
    { path: '/evaluations', name: 'evaluations', component: Evaluations },
    // One component for both: choosing another play leaves the evaluation as it is, so it is not read again.
    { path: '/evaluations/:id', name: 'evaluation', component: Evaluation, props: true },
    { path: '/evaluations/:id/plays/:result', name: 'play', component: Evaluation, props: true },
    { path: '/skills', name: 'skills', component: Skills },
    // The form of a new skill stands at `new`, before a skill's page: a skill named `new` (by a file, or a host's code)
    // has no page here, and the library lists it without a link. The form itself refuses the name.
    { path: '/skills/new', name: 'skill-new', component: SkillForm },
    { path: '/skills/:name', name: 'skill', component: Skill, props: true },
    { path: '/skills/:name/edit', name: 'skill-edit', component: SkillForm, props: true },
    { path: '/knowledge', name: 'knowledge', component: Knowledge },
    // The form of a new base stands at `new`, before a base's page, as the skills' does: a base named `new` (made by a host's
    // code) has no page here, and the library lists it without a link. The form itself refuses the name.
    { path: '/knowledge/new', name: 'knowledge-new', component: KnowledgeBaseForm },
    { path: '/knowledge/:name', name: 'knowledge-base', component: KnowledgeBase, props: true },
    { path: '/knowledge/:name/edit', name: 'knowledge-edit', component: KnowledgeBaseForm, props: true },
    // A document's form: a new one under its base, and an edit by the document's id, never by its name, which may be anything.
    { path: '/knowledge/:name/documents/new', name: 'knowledge-document-new', component: KnowledgeDocumentForm, props: true },
    { path: '/knowledge/:name/documents/:id/edit', name: 'knowledge-document-edit', component: KnowledgeDocumentForm, props: true },
    { path: '/tools', name: 'tools', component: Tools },
    { path: '/components', name: 'components', component: Components },
    // The application's settings and their changes (a flow's own settings' changes are `settings-changes`, under the flow).
    { path: '/settings', name: 'settings', component: Settings },
    { path: '/settings/changes', name: 'settings-history', component: SettingsHistory },
    // The edits kept in this browser and not saved; the head shows it while there are any.
    { path: '/unsaved', name: 'unsaved', component: Unsaved },
    { path: '/:pathMatch(.*)*', name: 'not-found', component: NotFound },
  ],
  scrollBehavior: (to, from, saved) => scrollFor(to, from, saved),
})

// The first page is where a reader starts, and another play of one evaluation, another pair of versions compared or
// another search of Flows is the same page: none moves focus.
router.afterEach((to, from, failure) => {
  if (failure) {
    return
  }

  document.title = pageTitle(to)

  if (from === START_LOCATION || inPlace(to, from)) {
    return
  }

  void nextTick(() => {
    void focusHeading()
  })
})

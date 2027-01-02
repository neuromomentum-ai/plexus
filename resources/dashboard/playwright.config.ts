import { defineConfig } from '@playwright/test'

// BASE_URL is the demo service as the browser service reaches it inside the Compose network (see docker-compose.yml).
// The `dashboard` project, which is most of the suite, and `docs-shots` run on that demo. Some files write rows that
// lists of flows, versions, runs, skills, bases, models, tokens or times show beside every other, so they stand in
// fifteen projects, each with a demo of its own (`demo-<project>`: its own server, its own queue worker and its own
// freshly seeded database), whose `baseURL` is BASE_URL with the host `demo` changed to `demo-<project>`: one file
// each, but for the two of `documents`, of `forms` and of `settings`, the three of `journey`, the four of `triggers-writing` and the six of `values`, which write no row of
// each other's. No file
// but untouched.spec.ts reads a list while another changes it; that one reads every flow of `values` and writes only
// `shapable`, and a flow saved meanwhile does it no harm. So the projects have no `dependencies` and the order does
// not matter; each file needs nothing that another left. What each writes:
// overrule.spec.ts (overruling) overrules, activates and withdraws on the flow `overrulable`.
// evaluate.spec.ts (evaluating) plays evaluations on the demo's queue, and every play is a run; it has a demo of its own
// also so that its plays, which are slow, are not slowed by the pages of other files.
// documents.spec.ts (documents) drafts a version of the flow `documented` with the documents its source gives.
// unsaved.spec.ts (documents) saves versions of the flows `editable` and `paid-order-thanks`, a case of `cased` and the time of `order-note`.
// skills.spec.ts (skills) saves a version of the flow `skilled`.
// skills-writing.spec.ts (writing) makes, edits and deletes skills of the library, which the library's page counts, and
// deletes every skill it made (`e2e-…`), also when a test fails.
// knowledge.spec.ts (knowledge) saves a version of the flow `informed` and drafts another with the library's documents.
// knowledge-writing.spec.ts (knowledge-writing) makes, edits and deletes bases of the library of knowledge and their
// documents, which the library's page counts, and deletes every base it made (`e2e-…`), also when a test fails.
// triggers-writing.spec.ts (triggers-writing) makes and deletes tokens of the flow `decide`, which the box of that flow
// lists, and deletes every token it made (`e2e-…`), also when a test fails.
// schedules-setting.spec.ts (triggers-writing) sets times of the flows `stock-check` and `daily-news` from the
// Schedules page, and puts back the times of both, also when a test fails.
// listener-setting.spec.ts (triggers-writing) sets the modes of the triggers of the flows `order-follow-up` and `support-mail`,
// which it has watch again, and `order-archive`, which it turns off again, also when a test fails; the watches the first two
// were seeded with, their counts and firings, do not come back, and each mode it sets, by a press or in putting it back,
// leaves a line in the flow's history of settings, which stays.
// flow-trigger.spec.ts (triggers-writing) saves versions of the flow `audit-trail`, which stay and are never activated, and
// sets the mode of the trigger of `paid-thanks-digest`, which it has watch again, also when a test fails; the watch it was
// seeded with does not come back.
// settings.spec.ts (settings) sets the application's settings and adds a model to the catalog, which every node's Model
// list offers, and puts back every value and model it changed, also when a test fails.
// tools-page.spec.ts (settings) sets the limits of two tools, which the page Tools and the changes of the settings show, and
// takes the limits away again, also when a test fails; the changes stay.
// going-on.spec.ts (journey) sends on a run of `weekly-report` and stops and sends back the run of `newsletter`.
// save-as-case.spec.ts (journey) saves a case of `cased`, which the cases' page and the flow's box count.
// skills-journey.spec.ts (journey) writes a skill, gives it to the agent of the flow `skilled`, saves versions of it,
// edits and deletes the skill, and reads what the version says at each step. It also leaves a case set
// (`played-journey`) on `skilled` and plays an evaluation of it, which adds two runs. It deletes the skill it made
// (`e2e-journey-…`), also when a test fails; the versions, the case set, the evaluation itself and its two runs stay.
// It reads `test.info().project.use.baseURL` for its own requests, so it follows its demo.
// waiting.spec.ts (waiting) plays runs of the flows `reviewed` and `paused` on the demo's queue, answers them and stops
// them, and stops every run it started, also when a test fails; the runs, which every list of runs counts, stay. So does
// the case set it gives `first-draft`.
// values.spec.ts and values-webkit.spec.ts (values) save nothing, but edit the flow `editable`, whose versions
// editing.spec.ts saves and whose Save button they read: so they stand in a project with a demo of its own.
// rows.spec.ts (values) saves versions of the flow `rated`, and untouched.spec.ts (values) of the flow `shapable`, whose
// versions shape.spec.ts saves in the `dashboard` project.
// transform.spec.ts (values) saves a version of the flow `news-digest` and plays a run of it on the demo's queue.
// foreach.spec.ts (values) saves a version of the flow `morning-stories`.
// forms.spec.ts (forms) saves versions of the flows `editable`, `reviewed`, `paused` and `audit-trail` and adds two models to the
// catalog, which every node's Model list offers.
// form-groups.spec.ts (forms) saves nothing: it opens the groups of a step's panel on the flow `editable` and adds no model.
// subflow.spec.ts (subflow) saves and activates a version of the flow `customer-note`, drafts and saves versions of
// `paid-order-thanks`, whose cases it edits, answers the run that waits, and starts one more and stops it; its demo
// alone is seeded with the flows that call flows.
// outside-agents.spec.ts (agents) offers the flow `daily-digest` as a tool, which the flow's box and the page Triggers
// list, and makes and deletes tokens of outside agents; it ends the offer and deletes every token it made (`e2e-…`), also
// when a test fails. The changes of settings the offer leaves in the flow's history stay.
// docs-shots.spec.ts takes the pictures of the documentation (docs/images/) from the demo and writes no row of it (the
// canvas's layout save apart): the `dashboard` project ignores it, and its own project, `docs-shots`, exists only when
// DOCS_SHOTS is set, as `make docs-shots` sets it. So does `docs-shots-subflow`, which takes run-called.png from `demo-subflow`.
// forms-shots.spec.ts takes the pictures of the forms' states (test-results/forms/), saving nothing: the `dashboard`
// project ignores it, and its own project, `forms-shots`, exists only when FORMS_SHOTS is set:
//   docker compose up -d --wait demo; docker compose run --rm -e FORMS_SHOTS=1 browser npx playwright test --project=forms-shots
//
// `make ui-e2e` starts the sixteen demos and runs everything. One of these files by hand needs only its own demo:
//   export PLEXUS_DEMO_DB=; docker compose up -d --wait demo-<project> && docker compose run --rm --no-deps browser npx playwright test e2e/<file> --project=<project>; docker compose rm -sf demo-<project>
// (the `export` clears a database handed over by an earlier `make demo DB=…`, as `make ui-e2e` does, which a
// `demo-<project>` would else serve with no `jobs` table; `--no-deps` keeps `demo`, which the browser service would
// otherwise start beside it, from starting: it publishes 127.0.0.1:8010, which a running `make demo` holds. No project
// waits for another.) A `dashboard` file is run the same way, with `demo` in place of `demo-<project>`, no `--no-deps`
// and `--project=dashboard`.
const ci = !!process.env.CI

// The address of the demo that is a project's own: BASE_URL with the host `demo` made `demo-<project>`. A BASE_URL with
// no `//demo:` in it is left as it is, so every project gets that one address.
const demoOf = (project: string) => process.env.BASE_URL?.replace('//demo:', `//demo-${project}:`)
if (process.env.BASE_URL && !process.env.BASE_URL.includes('//demo:')) {
  console.warn(`BASE_URL (${process.env.BASE_URL}) holds no //demo:, so the files that write rows share that one address and its database: run them one file at a time.`)
}
const ownDemo = (project: string, testMatch: string | string[]) => ({ name: project, testMatch, use: { baseURL: demoOf(project) } })
// The picture of docs-shots.spec.ts whose run only the demo of `subflow` has.
const OF_SUBFLOW = /run-called\.png/

export default defineConfig({
  testDir: 'e2e',
  outputDir: 'test-results',
  // CI is set by GitHub on every runner (docker-compose.yml hands it into the browser service): no test.only passes.
  forbidOnly: ci,
  // No retry, in CI or here: a test that fails once is a fault to mend, not a test to run again.
  retries: 0,
  // Two on a runner, whose two CPUs would otherwise give one: the `dashboard` project's demo serves one request at
  // a time, so more would only wait. Eight here, in place of the default, was measured and gave nothing (523 s against
  // 488 to 528).
  workers: ci ? 2 : undefined,
  globalTimeout: ci ? 45 * 60_000 : undefined,
  // A failure keeps its trace under test-results/ (ignored by git), to read what the page did around it.
  use: { baseURL: process.env.BASE_URL, browserName: 'chromium', trace: 'retain-on-failure' },
  // In CI the HTML report too, with the traces of what failed, to download from the run; never opened, since nobody is
  // there to look.
  reporter: ci ? [['list'], ['html', { open: 'never' }]] : [['list']],
  projects: [
    { name: 'dashboard', testIgnore: ['evaluate.spec.ts', 'overrule.spec.ts', 'documents.spec.ts', 'skills.spec.ts', 'skills-writing.spec.ts', 'knowledge.spec.ts', 'knowledge-writing.spec.ts', 'triggers-writing.spec.ts', 'schedules-setting.spec.ts', 'listener-setting.spec.ts', 'flow-trigger.spec.ts', 'settings.spec.ts', 'tools-page.spec.ts', 'skills-journey.spec.ts', 'going-on.spec.ts', 'save-as-case.spec.ts', 'waiting.spec.ts', 'values.spec.ts', 'values-webkit.spec.ts', 'rows.spec.ts', 'untouched.spec.ts', 'transform.spec.ts', 'foreach.spec.ts', 'forms.spec.ts', 'form-groups.spec.ts', 'subflow.spec.ts', 'outside-agents.spec.ts', 'unsaved.spec.ts', 'docs-shots.spec.ts', 'forms-shots.spec.ts'] },
    ownDemo('overruling', 'overrule.spec.ts'),
    ownDemo('evaluating', 'evaluate.spec.ts'),
    ownDemo('documents', ['documents.spec.ts', 'unsaved.spec.ts']),
    ownDemo('skills', 'skills.spec.ts'),
    ownDemo('writing', 'skills-writing.spec.ts'),
    ownDemo('knowledge', 'knowledge.spec.ts'),
    ownDemo('knowledge-writing', 'knowledge-writing.spec.ts'),
    ownDemo('triggers-writing', ['triggers-writing.spec.ts', 'schedules-setting.spec.ts', 'listener-setting.spec.ts', 'flow-trigger.spec.ts']),
    ownDemo('settings', ['settings.spec.ts', 'tools-page.spec.ts']),
    ownDemo('journey', ['skills-journey.spec.ts', 'going-on.spec.ts', 'save-as-case.spec.ts']),
    ownDemo('waiting', 'waiting.spec.ts'),
    ownDemo('values', ['values.spec.ts', 'values-webkit.spec.ts', 'rows.spec.ts', 'untouched.spec.ts', 'transform.spec.ts', 'foreach.spec.ts']),
    ownDemo('forms', ['forms.spec.ts', 'form-groups.spec.ts']),
    ownDemo('subflow', 'subflow.spec.ts'),
    ownDemo('agents', 'outside-agents.spec.ts'),
    ...(process.env.DOCS_SHOTS ? [{ name: 'docs-shots', testMatch: 'docs-shots.spec.ts', grepInvert: OF_SUBFLOW }, { ...ownDemo('subflow', 'docs-shots.spec.ts'), name: 'docs-shots-subflow', grep: OF_SUBFLOW }] : []),
    ...(process.env.FORMS_SHOTS ? [{ name: 'forms-shots', testMatch: 'forms-shots.spec.ts' }] : []),
  ],
})

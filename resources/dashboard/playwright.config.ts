import { defineConfig } from '@playwright/test'

// BASE_URL is the demo service as the browser service reaches it inside the Compose network (see docker-compose.yml).
// evaluate.spec.ts plays evaluations on the demo's queue, and every play is a run: it runs once every other file has
// run, so the runs it adds never change what another file reads of the list of runs, and its plays are not slowed by
// the others' pages. Run alone, it needs --no-deps (`npx playwright test evaluate.spec.ts --no-deps`), or every other
// file runs first. overrule.spec.ts overrules, activates and withdraws on the demo's flow `overrulable`, which lists of
// flows, versions and evaluations show beside every other: it runs once every other file but evaluate.spec.ts has run,
// and before that one, so that no file reads a list while it changes them. Run alone, it needs --no-deps too.
// documents.spec.ts drafts a version of the demo's flow `documented` with the documents its source gives, which lists of
// flows and versions show beside every other: it runs last, once every other file has run, so that no file reads a list
// while it changes it; and after evaluate.spec.ts, whose plays are slow, so that nothing of it runs while they are
// played. Run alone, it needs --no-deps too. skills.spec.ts saves a version of the demo's flow `skilled`, which lists of
// flows and versions show beside every other, as documents.spec.ts does: it runs after that one, last, so that no file
// reads a list while it changes it. Run alone, it needs --no-deps too. skills-writing.spec.ts makes, edits and deletes
// skills of the library, which the library's page counts and other files read: it runs after skills.spec.ts, last, and
// deletes every skill it made (`e2e-…`), also when a test fails. Run alone, it needs --no-deps too. knowledge.spec.ts
// saves a version of the demo's flow `informed` and drafts another with the library's documents, which lists of flows
// and versions show beside every other: it runs after skills-writing.spec.ts, last, so that no file reads a list while
// it changes it. Run alone, it needs --no-deps too. knowledge-writing.spec.ts makes, edits and deletes bases of the library
// of knowledge and their documents, which the library's page counts and other files read: it runs after knowledge.spec.ts,
// last, so that no file reads a list while it changes it, and deletes every base it made (`e2e-…`), also when a test fails.
// Run alone, it needs --no-deps too. triggers-writing.spec.ts makes and deletes tokens of the demo's flow `decide`, which
// the box of that flow lists: it runs after knowledge-writing.spec.ts, last, and deletes every token it made (`e2e-…`), also
// when a test fails. Run alone, it needs --no-deps too. settings.spec.ts sets the application's settings and adds a
// model to the catalog, which every node's Model list offers: it runs after triggers-writing.spec.ts, last, and puts back
// every value and model it changed, also when a test fails. Run alone, it needs --no-deps too. skills-journey.spec.ts
// writes a skill, gives it to the agent of the demo's flow `skilled`, saves versions of it, edits and deletes the skill,
// and reads what the version says at each step. It also leaves a case set (`played-journey`) on `skilled` and plays an
// evaluation of it, which adds two runs. It runs after settings.spec.ts, last, so that no file reads a list while it
// changes it, and deletes the skill it made (`e2e-journey-…`), also when a test fails; the versions, the case set, the
// evaluation itself and its two runs stay. Run alone, it needs --no-deps too. docs-shots.spec.ts takes the pictures of the
// documentation (docs/images/) from the demo and writes no row of it (the canvas's layout save apart): the `dashboard`
// project ignores it, and its own project, `docs-shots`, exists only when DOCS_SHOTS is set, as `make docs-shots` sets it.
const ci = !!process.env.CI

export default defineConfig({
  testDir: 'e2e',
  outputDir: 'test-results',
  // CI is set by GitHub on every runner (docker-compose.yml hands it into the browser service): no test.only passes.
  forbidOnly: ci,
  // No retry, in CI or here: a test that fails once is a fault to mend, not a test to run again.
  retries: 0,
  // Two on a runner, whose two CPUs would otherwise give one: the demo serves one request at a time, so more would
  // only wait.
  workers: ci ? 2 : undefined,
  globalTimeout: ci ? 45 * 60_000 : undefined,
  // A failure keeps its trace under test-results/ (ignored by git), to read what the page did around it.
  use: { baseURL: process.env.BASE_URL, browserName: 'chromium', trace: 'retain-on-failure' },
  // In CI the HTML report too, with the traces of what failed, to download from the run; never opened, since nobody is
  // there to look.
  reporter: ci ? [['list'], ['html', { open: 'never' }]] : [['list']],
  projects: [
    { name: 'dashboard', testIgnore: ['evaluate.spec.ts', 'overrule.spec.ts', 'documents.spec.ts', 'skills.spec.ts', 'skills-writing.spec.ts', 'knowledge.spec.ts', 'knowledge-writing.spec.ts', 'triggers-writing.spec.ts', 'settings.spec.ts', 'skills-journey.spec.ts', 'docs-shots.spec.ts'] },
    { name: 'overruling', testMatch: 'overrule.spec.ts', dependencies: ['dashboard'] },
    { name: 'evaluating', testMatch: 'evaluate.spec.ts', dependencies: ['overruling'] },
    { name: 'documents', testMatch: 'documents.spec.ts', dependencies: ['evaluating'] },
    { name: 'skills', testMatch: 'skills.spec.ts', dependencies: ['documents'] },
    { name: 'writing', testMatch: 'skills-writing.spec.ts', dependencies: ['skills'] },
    { name: 'knowledge', testMatch: 'knowledge.spec.ts', dependencies: ['writing'] },
    { name: 'knowledge-writing', testMatch: 'knowledge-writing.spec.ts', dependencies: ['knowledge'] },
    { name: 'triggers-writing', testMatch: 'triggers-writing.spec.ts', dependencies: ['knowledge-writing'] },
    { name: 'settings', testMatch: 'settings.spec.ts', dependencies: ['triggers-writing'] },
    { name: 'journey', testMatch: 'skills-journey.spec.ts', dependencies: ['settings'] },
    ...(process.env.DOCS_SHOTS ? [{ name: 'docs-shots', testMatch: 'docs-shots.spec.ts' }] : []),
  ],
})

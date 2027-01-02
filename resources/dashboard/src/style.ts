/** The classes the pages and their parts share, so that each look is written once. */

/** The title of a section of a page. */
export const headingClass = 'm-0 text-base font-semibold leading-6'
/** The title of a smaller block, such as a gate's summary. */
export const smallHeadingClass = 'm-0 text-sm font-semibold leading-[22px]'
/** A small grey head over a block of a panel. */
export const subheadClass = 'm-0 text-[13px] font-semibold leading-[18px] text-muted'
/** The caption of a table, set above its rows. */
export const captionClass = 'px-[18px] pb-2 pt-3.5 text-left text-base font-semibold leading-6'

/** A bordered section of a form page. */
export const sectionClass = 'flex min-w-0 flex-col gap-3 rounded-xl border border-line bg-surface px-6 py-5 max-sm:px-4'
/** A bordered panel with no padding of its own, and the head that sits at its top. */
export const panelClass = 'flex min-w-0 flex-col rounded-xl border border-line bg-surface'
export const panelHeadClass = 'flex flex-col gap-1 border-b border-line px-6 py-4'
/** A line of words under such a head. */
export const panelWordsClass = 'm-0 px-6 py-3 text-muted'

/** A list with no marks and no room of its own, its items the gap given apart. */
export const plainListOf = (gap: string): string => `m-0 flex list-none flex-col ${gap} p-0`
/** The same list as rows, shown only under the width the class given hides it from. */
export const narrowRowsOf = (hide: string): string => `m-0 flex list-none flex-col p-0 ${hide}`
/** A set of fields with no frame and no room of its own, its parts the gap given apart. */
export const bareSetOf = (gap: string): string => `m-0 flex min-w-0 flex-col ${gap} border-0 p-0`

/** A box that may shrink in a row and breaks a long word. */
export const wrapClass = 'min-w-0 [overflow-wrap:anywhere]'
/** A line under a heading that is no field's help. */
export const helpClass = `m-0 ${wrapClass} text-muted`
/** A label of a form page's field. */
export const formLabelClass = 'font-semibold'
/** Code in the page's own size, with no ligatures. */
export const codeClass = 'font-mono text-[13px] [font-variant-ligatures:none]'
/** Code in a note, a size smaller than the page's. */
export const noteCodeClass = 'font-mono text-[12px] text-ink'
/** Mono text in a table. */
export const monoClass = 'font-mono text-[13px]'
/** A path or a file's name inside a muted sentence, in the mono face and the text's ink. */
export const pathsCodeClass = `${monoClass} text-ink [overflow-wrap:anywhere]`
/** The name or id of a row, in mono and medium weight. */
export const monoNameClass = 'font-mono text-[13px] font-medium'
/** A link by a name, which may break over lines. */
export const nameLink = 'font-medium text-ink underline'
/** A link to a run, kept on one line. */
export const runLink = `whitespace-nowrap ${nameLink}`

/** A one-line box of a form page, 36 px high, and the same 40 px high. */
/** The box of a control of a form page, its height and width the caller's. */
export const inputBoxClass = 'box-border min-w-0 rounded-lg border border-solid bg-surface px-2.5 text-ink'
export const inputClass = `${inputBoxClass} h-9 w-full`
export const tallInputClass = 'box-border h-10 w-full min-w-0 rounded-lg border border-solid bg-surface px-3 text-ink'
/** The tall box of a name, set in the monospace face. */
export const tallNameInputClass = `${tallInputClass} ${monoClass}`
/** A text box of a form page, as wide as its column. */
export const boxedAreaClass = 'box-border block w-full min-w-0 resize-y rounded-lg border border-solid bg-surface px-2.5 py-2 text-ink'

/** A button of a form page, 36 px high. */
export const formButtonClass = 'h-9 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-semibold text-ink'
/** A secondary button, 32 px high. */
export const secondaryButtonClass = 'h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink'
/** A secondary button, 32 px high, its sides narrower. */
export const secondaryButtonNarrowClass = 'h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 font-medium text-ink'
/** A secondary button, 28 px high, its words a size smaller. */
export const secondaryButton28Class = 'h-7 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 text-[13px] font-medium leading-[18px] text-ink'
/** A secondary button, 30 px high. */
export const secondaryButton30Class = 'h-[30px] cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 font-medium text-ink'
/** A secondary button, 34 px high. */
export const secondaryButton34Class = 'h-[34px] cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink'
/** A secondary button, 36 px high. */
export const secondaryButton36Class = 'h-9 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-medium text-ink'
/** A secondary button, 40 px high. */
export const secondaryButton40Class = 'h-10 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-medium text-ink'
/** The look of a button in a row of a list; its size and its corners come with each use. */
export const listButtonClass = 'cursor-pointer border border-solid border-line-strong bg-surface font-medium text-ink'
/** The red button of a delete, 32 px high. */
export const dangerButtonClass = 'h-8 cursor-pointer rounded-lg border border-solid border-fail bg-fail px-3 font-semibold text-surface'
/** The accent button, 32 px high. */
export const accentButtonClass = 'h-8 cursor-pointer rounded-lg border border-solid border-accent bg-accent px-3 font-semibold text-surface'
/** The accent button, 38 px high. */
export const accentButton38Class = 'h-[38px] cursor-pointer rounded-lg border border-solid border-accent bg-accent px-4 font-semibold text-surface'
/** The accent button, 40 px high. */
export const accentButton40Class = 'h-10 cursor-pointer rounded-lg border border-solid border-accent bg-accent px-4 font-semibold text-surface'
/** A link drawn as the accent button, 36 px high. */
export const accentLinkClass = 'flex h-9 flex-none items-center rounded-lg border border-solid border-accent bg-accent px-3.5 font-semibold text-surface no-underline'
/** The shape of a chip that says where a model or a setting comes from; its colours come with each use. */
export const chipClass = 'inline-flex h-[22px] items-center whitespace-nowrap rounded-full px-2 text-[12px] font-medium'
/** The chip of what the config says. */
export const configChipClass = `${chipClass} bg-badge text-muted`
/** The chip of what is set here on the Settings page. */
export const hereChipClass = `${chipClass} bg-fail-tint text-fail-ink`
/** The chip of the default model. */
export const defaultChipClass = `${chipClass} bg-ink text-surface`
const hungClass = 'pointer-events-none absolute left-1/2 top-full -translate-x-1/2 whitespace-nowrap rounded-full'
/** What hangs under the middle of a card of a run's map; its height and colours are the caller's. */
export const underCardClass = `${hungClass} px-4 text-[20px]`
/** The same under a card of the editor, at a card's own sizes. */
export const underSmallCardClass = `${hungClass} mt-[7px] px-2 text-xs leading-5`

/** A button of the Settings page, 32 px high and 36 px under 1024 px. */
export const settingsButtonClass = 'box-border h-8 cursor-pointer whitespace-nowrap rounded-lg border border-solid border-line-strong bg-surface px-3 font-semibold text-ink max-lg:h-9'
/** The Settings page's button back to the config's value, which wraps because that value may be long (the digest's addresses). */
export const backButtonClass = 'box-border min-h-8 max-w-full cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 py-1 text-left font-semibold text-ink [overflow-wrap:anywhere] max-lg:min-h-9'

const strokeIcon = 'fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]'
/** A stroke icon on its own. */
export const iconClass = `flex-none ${strokeIcon}`
/** A stroke icon beside a line of text, set down 2 px. */
export const lineIconClass = `mt-0.5 flex-none ${strokeIcon}`
/** A stroke icon beside a line of text, set down 3 px. */
export const lineIconLowClass = `mt-[3px] flex-none ${strokeIcon}`
/** A button that reads as a link. */
export const linkButtonClass = 'cursor-pointer border-0 bg-transparent p-0 text-ink underline'
/** The same in medium weight, among other words. */
export const textButtonClass = 'cursor-pointer border-0 bg-transparent p-0 font-medium text-ink underline'
/** The action at the foot of a form, 38 px high; the colours come with each use. */
export const actionClass = 'box-border flex h-[38px] cursor-pointer items-center justify-center rounded-lg border border-solid px-3.5 font-semibold max-sm:w-full'

/** The fill of the button that saves a form, with actionClass. */
export const saveActionClass = 'border-accent bg-accent px-4 text-surface'

/** A cell of a table with close rows, and of one with a little more room. */
export const tableCellClass = 'px-2 py-[7px]'
export const listCellClass = 'px-2 py-2.5'
/** A cell of a table that reads as columns, top-aligned, wrapping long words, flush at both ends, and the same with more room. */
export const cellClass = 'px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0'
export const looseCellClass = 'px-3 py-[9px] align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0'

/** A control of a list's filter. */
export const filterControlClass = 'h-9 rounded-lg border border-line-strong bg-surface px-2.5 text-ink'

/** The panel beside the canvas: under the drawing on a narrow screen, at its right from 1024 px. */
export const sidePanelClass = 'relative flex min-w-0 flex-col border-0 border-t border-solid border-line bg-surface lg:border-t-0 lg:border-l'
/** The head of that panel, with a rule under it. */
export const sidePanelHeadClass = 'flex flex-wrap items-baseline gap-x-2.5 gap-y-1 border-b border-line px-4 py-3.5'
/** What the panel holds under its head. */
export const sidePanelBodyClass = 'flex flex-col gap-4 px-4 pb-4 pt-3.5'
/** The same for a panel whose parts bring their own room, so that a group stands on the next with one rule between. */
export const sidePanelPartsClass = 'flex flex-col px-4 pb-4 pt-3.5'
/** A part of that panel with a rule over it from edge to edge: a group, or what stands after one. */
export const sidePanelBandClass = '-mx-4 border-0 border-t border-solid border-line px-4'
/** A box of a flow's page. */
export const flowBoxClass = 'flex min-w-0 flex-col gap-2.5 rounded-xl border border-line bg-surface px-[18px] py-4'
/** The way into a page, a filled button; under 640 px as wide as what holds it. */
export const wayInClass = 'primary-action h-9 justify-center px-3.5 font-semibold max-sm:w-full'
/** A button of words in the canvas's view bar, a rule at its left. */
export const canvasToolClass = 'h-[30px] cursor-pointer border-0 border-l border-solid border-line bg-surface px-2.5 text-[13px] text-ink'

/** The column of a page that takes the frame. */
export const frameColumnClass = 'flex w-full min-w-0 flex-col gap-5'
/** The link at the right of the head of Settings and of Tools. */
export const pageLinkClass = 'box-border flex h-9 flex-none items-center rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-semibold text-ink no-underline max-sm:px-3'
/** The tinted box of what failed or was refused, its layout the caller's. */
const failTintClass = 'rounded-lg bg-fail-tint px-3 py-2.5 text-fail-ink'
/** A rule down the left of what belongs together, set in from it. */
export const leftRuleClass = 'border-0 border-l-2 border-solid border-line pl-3'
/** A list in a frame of its own, with no marks; its rows are `framedRowClass`. */
export const framedListClass = 'm-0 flex list-none flex-col rounded-lg border border-solid border-line p-0'
/** A row of a framed list, a line between it and the one before. */
export const framedRowClass = 'flex min-w-0 flex-col gap-0.5 border-t border-line px-3 py-2.5 first:border-t-0'
/** A section of Settings or of Tools in an edge of its own, its fill the caller's. */
export const sectionCardClass = 'flex min-w-0 flex-col gap-3 rounded-xl border border-line px-6 py-5 max-sm:px-4 max-sm:py-4'
/** The box of a save refused, with what mends it under its sentence. */
export const refusalClass = `flex min-w-0 flex-col items-start gap-2 ${failTintClass}`
/** The line in place of a page's changes while the tables they are kept in are missing. */
export const unmigratedClass = `m-0 ${failTintClass}`
/** The grid of a list of cards: as many to a row as are 720 px wide, and one alone spans the row. */
export const cardGridClass = 'grid grid-cols-[repeat(auto-fit,minmax(min(100%,720px),1fr))] gap-5'
/** The same grid for a list drawn as `ul`. */
export const cardListClass = `${cardGridClass} m-0 list-none p-0`
/** The breadcrumb over a page's heading. */
export const crumbsClass = 'flex min-w-0 flex-wrap items-center gap-2 text-muted'
/** A page's title that is a size smaller under 640 px. */
export const pageTitleClass = 'm-0 text-2xl font-bold leading-8 max-sm:text-xl max-sm:leading-7'
/** The box that says why a page has nothing to list yet. */
export const noticeBoxClass = 'flex flex-col gap-1.5 rounded-xl border border-line bg-surface px-5 py-4'
/** The buttons at the end of a form page; under 640 px one under another, each as wide as the form. */
export const formActionsClass = 'flex min-w-0 flex-wrap items-center gap-3 max-sm:flex-col max-sm:items-stretch'

/** The head of a library's list page: the title and its lead, with the button that makes a new one at the right. */
export const libraryHeadClass = 'flex w-full flex-wrap items-center gap-3'
/** The upper part of such a card: the name and what is said of it, with the card's button at the right. */
export const libraryCardHeadClass = 'flex flex-wrap items-start gap-x-6 gap-y-3 px-6 py-[18px]'
/** The head of the page of one skill or one base: what it is, with the ways into writing at the right. */
export const libraryPageHeadClass = 'flex w-full flex-wrap items-start gap-x-6 gap-y-3'
/** The badge that says where a skill comes from. */
export const originBadgeClass = 'rounded-md bg-badge px-2 py-px text-xs font-medium leading-4'
/** The Delete button of the page of one skill or one base, in the failing ink. */
export const deleteButtonClass = 'h-9 cursor-pointer rounded-lg border border-solid border-fail bg-surface px-3.5 font-medium text-fail-ink'

/** The label over a choice of a list's filter. */
export const filterLabelClass = 'flex flex-col gap-1 text-[13px] font-semibold text-muted'
/** A link that reads as a secondary button, of the height given. */
export const secondaryLinkOf = (height: string): string => `flex ${height} items-center rounded-lg border border-line-strong px-3 font-medium text-ink no-underline`
/** The small button under a long text that shows all of it, or shows it another way. */
export const showButtonClass = 'h-7 cursor-pointer rounded-lg border border-line-strong bg-surface px-2.5 font-medium text-ink'
/** The shape of a button that acts on a version; its colours say whether it can be pressed. */
export const versionButtonClass = 'h-8 rounded-lg border border-solid px-3 font-medium'
/** A button at the right with the reason it is off before it; they wrap when they must. */
export const endRowClass = 'flex min-w-0 flex-wrap items-center justify-end gap-x-2 gap-y-1'

/** The lines of a refusal said as an alert in a dialog. */
export const alertLinesClass = 'flex min-w-0 flex-col gap-1 text-[13px] text-fail-ink'
/** A name and what is held under it on one line, which wraps when it must. */
export const pairLineClass = 'flex min-w-0 flex-wrap items-baseline gap-x-2 gap-y-0.5'
/** A block of stored text or JSON, shown as it is stored. */
export const codeBlockClass = 'm-0 w-full whitespace-pre-wrap break-words rounded-lg border border-line bg-ground px-3 py-2.5 font-mono text-[13px] leading-5'
/** A long text unfolded: twenty lines of it, the rest by scrolling. */
export const scrolledTextClass = 'max-h-[422px] overflow-y-auto'
/** A row of lines one under another, with a rule over it. */
export const ruledRowClass = 'flex flex-col gap-0.5 border-t border-line px-[18px] py-3'
/** A row of a list inside a box of a flow's page or of the triggers', with a rule over each but the first. */
export const boxRowClass = 'flex min-w-0 flex-col gap-0.5 border-t border-line py-2.5 first:border-t-0 first:pt-1'
/** An address others call, or a token made, in the mono face, whole on as many lines as it takes. */
export const addressCodeClass = 'block max-w-full whitespace-pre-wrap rounded-lg border border-line bg-badge px-2.5 py-1.5 font-mono text-[13px] [overflow-wrap:anywhere]'
/** The box that says what failed. */
export const failBoxClass = `flex flex-col gap-1 ${failTintClass}`
/** A box of an evaluation's page. */
export const evaluationBoxClass = 'flex flex-col gap-1.5 rounded-xl border border-line bg-surface px-[18px] pb-4 pt-3.5'
/** A card that keeps its width in a row; where it may shrink, panelClass is the one to use. */
export const cardClass = 'flex flex-col rounded-xl border border-line bg-surface'
/** The search box at the head of a menu of choices. */
export const menuSearchClass = 'flex flex-none flex-col gap-1.5 px-2 pb-1.5 pt-2'
/** A row whose two ends stand apart and wrap when they must, the gap given between its lines. */
export const spreadRowOf = (gap: string): string => `flex flex-wrap items-center justify-between gap-x-4 ${gap}`
/** The card of one flow's time or trigger where the table does not fit. */
export const itemCardClass = 'flex min-w-0 flex-col gap-1.5 rounded-xl border border-line bg-surface px-4 py-3.5'
/** A row of controls that stand one under another under 640 px. */
export const foldingRowClass = 'flex min-w-0 flex-col items-stretch gap-2 sm:flex-row sm:items-center'
/** A mark drawn with a rounded stroke of two. */
export const boldIconClass = 'flex-none fill-none stroke-current stroke-2 [stroke-linecap:round] [stroke-linejoin:round]'
/** A line of words and a button or a link, which wraps when it must. */
export const wrapLineClass = 'm-0 flex flex-wrap items-center gap-x-3 gap-y-1'

/** A cell of the tables on Settings. */
export const settingsCellClass = 'px-3 py-2 align-middle first:pl-0 last:pr-0'
/** A column's head in the tables on Settings. */
export const settingsHeadClass = `${settingsCellClass} font-medium text-muted`

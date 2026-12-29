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

/** A box that may shrink in a row and breaks a long word. */
export const wrapClass = 'min-w-0 [overflow-wrap:anywhere]'
/** A line of help under a heading or a control. */
export const helpClass = `m-0 ${wrapClass} text-muted`
/** A label of a form page's field. */
export const formLabelClass = 'font-semibold'
/** Code in the page's own size, with no ligatures. */
export const codeClass = 'font-mono text-[13px] [font-variant-ligatures:none]'
/** Code in a note, a size smaller than the page's. */
export const noteCodeClass = 'font-mono text-[12px] text-ink'
/** Mono text in a table. */
export const monoClass = 'font-mono text-[13px]'
/** The name or id of a row, in mono and medium weight. */
export const monoNameClass = 'font-mono text-[13px] font-medium'
/** A link by a name, which may break over lines. */
export const nameLink = 'font-medium text-ink underline'
/** A link to a run, kept on one line. */
export const runLink = `whitespace-nowrap ${nameLink}`

/** A one-line box of a form page, 36 px high, and the same 40 px high. */
export const inputClass = 'box-border h-9 w-full min-w-0 rounded-lg border border-solid bg-surface px-2.5 text-ink'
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

/** A cell of a table with close rows, and of one with a little more room. */
export const tableCellClass = 'px-2 py-[7px]'
export const listCellClass = 'px-2 py-2.5'
/** A cell of a table that reads as columns, top-aligned, wrapping long words, flush at both ends, and the same with more room. */
export const cellClass = 'px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0'
export const looseCellClass = 'px-3 py-[9px] align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0'

/** A control of a list's filter. */
export const filterControlClass = 'h-9 rounded-lg border border-line-strong bg-surface px-2.5 text-ink'

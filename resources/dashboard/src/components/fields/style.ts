/** The classes the form's fields share, so that every control looks and sizes alike: as wide as its column, never wider. */

import { plainListOf, sidePanelBandClass, wrapClass } from '../../style'

/** The heading of a group of fields, the size of a field's label wherever it stands. */
export const groupHeadingClass = 'text-[13px] font-medium leading-[18px] text-ink'
/** The controls of a group of fields, set in under its label. */
export const groupedClass = 'flex min-w-0 flex-col gap-3 border-0 border-l-2 border-solid border-line pl-3'
/** A field's label; inside a box marked `data-inner` (a class's, a guard's options, a model's settings), smaller and grey. */
export const labelClass = `${groupHeadingClass} in-data-inner:text-[12px] in-data-inner:leading-4 in-data-inner:text-muted`
/** The name of a field of an input, in code. */
export const fieldNameClass = 'font-mono text-[13px] font-semibold text-ink'
/** The small grey head over a part of a field's rows (Leaves by, Pattern, Field). */
export const fieldSubheadClass = 'text-[13px] font-semibold leading-[18px] text-muted'
/** A control of the width given. */
export const controlOf = (width: string): string => `h-8 ${width} min-w-0 rounded-lg border bg-surface px-2 text-ink`
/** A control that takes no typing and still reads, of the width given: its text in the muted grey on the badge's ground. */
export const offControlOf = (width: string): string => `h-8 ${width} min-w-0 cursor-not-allowed rounded-lg border bg-badge px-2 text-muted`
export const controlClass = controlOf('w-full')
export const offControlClass = offControlOf('w-full')
export const areaClass = 'block w-full min-w-0 resize-y rounded-lg border bg-surface px-3 py-2 leading-5 text-ink'
/** A text box that starts one line high, as high as a control, and grows to its text. */
export const lineAreaClass = 'block w-full min-w-0 resize-none rounded-lg border bg-surface px-3 py-[5px] leading-5 text-ink'
export const errorClass = 'm-0 flex items-start gap-1.5 text-[14px] leading-5 text-fail-ink'

/** A number box 96 px wide, in mono and with no spinner: a temperature, the number of a duration. */
export const shortClass = 'w-24 font-mono text-[13px] [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none'
/** The unit of a duration, 120 px wide beside its number. */
export const unitClass = controlOf('w-30')

/** The text of a field opened wide: it takes the height the dialog has left and scrolls inside itself, and is not resized by hand. */
export const areaWide = 'block min-h-0 w-full min-w-0 flex-1 resize-none rounded-lg border bg-surface p-3 text-ink'
/** A note under a control, in the form's size. */
export const noteClass = `m-0 ${wrapClass} text-[13px] leading-[18px]`
/** A sentence of a step's panel, in the size of a help. */
const panelSentenceClass = `m-0 ${wrapClass} text-[14px] leading-5`
/** The sentence under a field that explains it: every help takes this, and no colour beside it. */
export const fieldHelpClass = `${panelSentenceClass} text-help`
/** The sentence of what a step of a type does, at the top of its panel. */
export const typeSentenceClass = `${panelSentenceClass} text-ink`
/** A part of a step's panel that no group holds: a column, with no room taken where it holds nothing. */
export const openPartClass = 'flex min-w-0 flex-col gap-4 pb-4 empty:hidden'
/** What stands after the parts of a step's settings: under a rule of its own where a group is above it. */
export const afterPartsClass = (grouped: boolean): string =>
  grouped ? `${sidePanelBandClass} py-4` : 'pb-4'
/** The small, quiet button in a label's row that opens the field wide: the secondary button, smaller. */
export const wideButtonClass = 'h-6 flex-none cursor-pointer rounded-md border border-solid border-line-strong bg-surface px-2 text-[12px] font-medium leading-4 text-ink'

/** What a button looks like while it can act, and while it cannot. */
export const buttonOnClass = 'cursor-pointer bg-surface text-ink'
export const buttonOffClass = 'cursor-not-allowed bg-badge text-muted'

/** The same, with the quiet border of a secondary button, and the accent button that can act. */
export const borderedOnClass = `border-line-strong ${buttonOnClass}`
export const borderedOffClass = `border-line-strong ${buttonOffClass}`
export const primaryOnClass = 'cursor-pointer border-accent bg-accent text-surface'

/** What a button looks like while it has aria-disabled: the quiet grey, with or without the border turned quiet. */
export const inertClass = 'aria-disabled:cursor-not-allowed aria-disabled:bg-badge aria-disabled:text-muted'
export const inertBorderedClass = `aria-disabled:border-line-strong ${inertClass}`

/** The same look for a button that is `disabled`, and for every control under a fieldset that is (`off:`, styles.css). */
export const offClass = 'off:cursor-not-allowed off:border-line-strong off:bg-badge off:text-muted'

/** A button of a field's rows (Move up, Remove, Add a field), and the same button while it cannot act. */
export const rowButtonClass = `h-7 flex-none rounded-md border border-solid border-line-strong px-2 text-[12px] font-medium leading-4 ${buttonOnClass}`
export const rowButtonOffClass = `h-7 flex-none rounded-md border border-solid border-line-strong px-2 text-[12px] font-medium leading-4 ${buttonOffClass}`

/** A checkbox of 16 px in a line of a form or a list. */
export const checkClass = 'm-0 size-4 flex-none cursor-pointer accent-ink'

/** The border's colour: one of two classes, never both, so the order of the stylesheet decides nothing. */
export const borderOf = (refused: boolean): string => (refused ? 'border-fail' : 'border-line-strong')

/** The same parts in a larger form (the form of a time): controls 36 px high, the text in the page's own size. */
export const roomyLabelClass = 'font-semibold text-ink'
export const roomyControlClass = 'h-9 w-full min-w-0 rounded-lg border bg-surface px-2.5 text-ink'
export const roomyAreaClass = 'block w-full min-w-0 resize-y rounded-lg border bg-surface px-2.5 py-2 text-ink'
export const roomyNoteClass = `m-0 ${wrapClass}`

/** The box of a group or an item. Narrower at the sides under 640 px, so an item's three buttons keep to one line inside two boxes at 375 px. */
export const groupBoxClass = 'm-0 min-w-0 rounded-lg border border-solid border-line px-2 pb-3 pt-1 sm:px-3'

/** The box of one row of a field's rows: a case, a class, a condition, a field of an input. */
export const rowBoxClass = 'm-0 min-w-0 rounded-lg border border-solid border-line px-3 pb-3 pt-1'
/** The same, its parts one under another and a gap apart. */
export const stackedRowBoxClass = 'm-0 flex min-w-0 flex-col gap-2 rounded-lg border border-solid border-line px-3 pb-3 pt-1'
/** The legend of a row; of a row a person names, whose long name breaks; and of a row named in code. */
export const rowLegendClass = 'max-w-full px-1 text-[13px] font-semibold leading-[18px] text-ink'
export const rowNameLegendClass = `${rowLegendClass} [overflow-wrap:anywhere]`
export const rowCodeLegendClass = 'max-w-full px-1 font-mono text-[13px] font-semibold leading-[18px] text-ink [overflow-wrap:anywhere]'
/** The label of a checkbox in a row, the checkbox before its words. */
export const checkLabelClass = 'flex min-w-0 cursor-pointer items-start gap-2 py-0.5 text-[13px] font-medium leading-[18px] text-ink'
/** The rows of a field as a reader sees them, in the form's size. */
export const readRowsClass = `${plainListOf('gap-2')} text-[13px] leading-[18px]`
/** A control and the buttons beside it; under 640 px one under another. */
export const controlRowClass = 'flex min-w-0 flex-col items-stretch gap-1.5 sm:flex-row sm:items-center sm:gap-2'

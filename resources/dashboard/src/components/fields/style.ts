/** The classes the form's fields share, so that every control looks and sizes alike: as wide as its column, never wider. */
export const labelClass = 'text-[13px] font-medium leading-[18px] text-ink'
export const controlClass = 'h-8 w-full min-w-0 rounded-lg border bg-surface px-2 text-ink'
export const areaClass = 'block w-full min-w-0 resize-y rounded-lg border bg-surface px-3 py-2 leading-5 text-ink'
/** A text box that starts one line high, as high as a control, and grows to its text. */
export const lineAreaClass = 'block w-full min-w-0 resize-none rounded-lg border bg-surface px-3 py-[5px] leading-5 text-ink'
export const errorClass = 'm-0 flex items-start gap-1.5 text-[13px] leading-[18px] text-fail-ink'

/** The text of a field opened wide: it takes the height the dialog has left and scrolls inside itself, and is not resized by hand. */
export const areaWide = 'block min-h-0 w-full min-w-0 flex-1 resize-none rounded-lg border bg-surface p-3 text-ink'
/** A note under a control, in the form's size. */
export const noteClass = 'm-0 min-w-0 text-[13px] leading-[18px] [overflow-wrap:anywhere]'
/** The small, quiet button in a label's row that opens the field wide: the secondary button, smaller. */
export const wideButtonClass = 'h-6 flex-none cursor-pointer rounded-md border border-solid border-line-strong bg-surface px-2 text-[12px] font-medium leading-4 text-ink'

/** The border's colour: one of two classes, never both, so the order of the stylesheet decides nothing. */
export const borderOf = (refused: boolean): string => (refused ? 'border-fail' : 'border-line-strong')

/** The same parts in a larger form (the form of a time): controls 36 px high, the text in the page's own size. */
export const roomyLabelClass = 'font-semibold text-ink'
export const roomyControlClass = 'h-9 w-full min-w-0 rounded-lg border bg-surface px-2.5 text-ink'
export const roomyAreaClass = 'block w-full min-w-0 resize-y rounded-lg border bg-surface px-2.5 py-2 text-ink'
export const roomyNoteClass = 'm-0 min-w-0 [overflow-wrap:anywhere]'

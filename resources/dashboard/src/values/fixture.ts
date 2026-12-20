/**
 * Gives jsdom's Range the layout calls an editor of @codemirror/view makes, each answering an empty box: jsdom draws
 * nothing. Called once by every test file that mounts an editor.
 */
export function stubLayout(): void {
  const empty = (): DOMRect => new DOMRect(0, 0, 0, 0)
  const none = (): DOMRectList => Object.assign([], { item: () => null }) as unknown as DOMRectList

  Range.prototype.getBoundingClientRect ??= empty
  Range.prototype.getClientRects ??= none
}

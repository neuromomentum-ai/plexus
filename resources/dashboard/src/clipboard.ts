/**
 * Copies a text to the clipboard: by `navigator.clipboard` where the page is a secure context (HTTPS or localhost) and has
 * it; else by selecting the element's text and the browser's copy command, the selection cleared after. False when neither
 * copies. The text is never logged, stored or kept: a token is copied through here.
 */
export async function copyText(text: string, from: HTMLElement | null): Promise<boolean> {
  if (window.isSecureContext && typeof navigator.clipboard?.writeText === 'function') {
    try {
      await navigator.clipboard.writeText(text)

      return true
    } catch {
      // Refused (a permission, a page not focused): the selection may still copy.
    }
  }

  if (from === null) {
    return false
  }

  const selection = window.getSelection()

  try {
    const range = document.createRange()
    range.selectNodeContents(from)
    selection?.removeAllRanges()
    selection?.addRange(range)

    return document.execCommand('copy')
  } catch {
    return false
  } finally {
    selection?.removeAllRanges()
  }
}

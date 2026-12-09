/** What the page hands to the interface: a data block, so a strict Content-Security-Policy has nothing to refuse. */
export interface Config {
  path: string
  /** The way back to a place of the host's own that its config names (a label and an address), or null. */
  back: { label: string; url: string } | null
}

let cached: Config | null = null

/** A way back is a label and an address, both said; anything else is none. */
function backOf(value: unknown): Config['back'] {
  if (typeof value !== 'object' || value === null) {
    return null
  }

  const { label, url } = value as Record<string, unknown>

  return typeof label === 'string' && label !== '' && typeof url === 'string' && url !== '' ? { label, url } : null
}

export function config(): Config {
  if (cached) {
    return cached
  }

  try {
    const block = document.getElementById('plexus-config')
    const parsed: unknown = JSON.parse(block?.textContent ?? '')

    if (typeof parsed === 'object' && parsed !== null && typeof (parsed as Config).path === 'string') {
      cached = { path: (parsed as Config).path, back: backOf((parsed as Record<string, unknown>).back) }
      return cached
    }
  } catch {
    // Falls through to the one error below.
  }

  throw new Error("The dashboard's page carries no config.")
}

/** For tests only: the next call reads the block again. */
export function resetConfig(): void {
  cached = null
}

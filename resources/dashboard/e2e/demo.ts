/** The header with which the demo answers as one who may only read. */
export const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }

/** The header with which the demo answers as one who may arrange the drawing but not edit it. */
export const ARRANGER = { 'X-Plexus-Demo-Arranger': '1' }

/** A text that is no markup once it is shown: an image whose failure would change the title. */
export const MARKUP = '<img src=x onerror="document.title=\'broken\'">Is this shown as text?'

export const NAME = { 'X-Plexus-Demo-Name': 'ada@example.com' }

/** What each part of a case's form is given to say its faults: the server's answers by field, and the id of a field by its path. */
export interface CaseFaultProps {
  faults: Record<string, string[]>
  idOf: (path: string) => string
}

/** What a part of a case's form is given that draws one piece of the form. */
export interface CasePartProps<F> extends CaseFaultProps {
  form: F
  /** A line at the end of the part. */
  note?: string
}

/** What a part of a case's form tells: a field typed in, and rows that moved under a prefix. */
export type CasePartEmits = { typed: [path: string]; moved: [prefix: string] }

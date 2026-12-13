import { count } from './format'

/** The words a row of a list says where the table of the same facts has a column's heading. */
export const ROW = {
  by: 'by',
  endedAt: 'ended at',
  noCost: 'no cost',
  plays: (n: number) => count(n, 'play', 'plays'),
  passed: 'passed',
} as const

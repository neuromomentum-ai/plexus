/** A new list after a value is ticked (appended once) or unticked (taken out where it is). */
export function nextTicked<T>(list: readonly T[], value: T, ticked: boolean): T[] {
  return ticked ? (list.includes(value) ? [...list] : [...list, value]) : list.filter((item) => item !== value)
}

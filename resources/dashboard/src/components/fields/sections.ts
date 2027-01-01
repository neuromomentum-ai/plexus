import type { Field, Section } from '../../types'

/** A form as its type arranges it: the fields that stand open, then each group with its fields. */
export interface Arranged {
  open: Field[]
  groups: { section: Section; fields: Field[] }[]
}

/**
 * The fields in no group, or whose `section` names no group, in the order of the form; then each group that holds a
 * field, in the order of `sections`, its fields in the order of the form. Of two groups of one name the first is kept.
 */
export function arranged(form: readonly Field[], sections: readonly Section[]): Arranged {
  const names = sections.map((section) => section.name)

  return {
    open: form.filter((field) => field.section === undefined || !names.includes(field.section)),
    groups: sections
      .filter((section, at) => names.indexOf(section.name) === at)
      .map((section) => ({ section, fields: form.filter((field) => field.section === section.name) }))
      .filter((group) => group.fields.length > 0),
  }
}

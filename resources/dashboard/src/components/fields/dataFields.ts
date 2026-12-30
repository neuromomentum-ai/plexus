/** The components of the kinds that hold values of the run and are given the same things of the node. */
import type { Component } from 'vue'
import type { Field } from '../../types'
import DataField from './DataField.vue'
import ShapedField from './ShapedField.vue'
import ValueField from './ValueField.vue'

export const DATA_FIELDS: Partial<Record<Field['kind'], Component>> = {
  values: DataField,
  shaped: ShapedField,
  value: ValueField,
}

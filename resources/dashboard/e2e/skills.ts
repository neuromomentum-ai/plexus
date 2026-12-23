import type { Page } from '@playwright/test'
import { isSaveOf } from './editable'
import { panelOf } from './page'

export const SKILLED_VERSIONS = '/plexus/flows/skilled/versions'
export const SKILLS_PAGE = '/plexus/skills'
export const DRAFT_MESSAGE = '/plexus/skills/draft-message'
export const OFFICE_HOURS = '/plexus/skills/office-hours'
export const OFFICE_HOURS_EDIT = '/plexus/skills/office-hours/edit'
export const NEW_SKILL = '/plexus/skills/new'
export const VALID = 'The graph is valid: 3 nodes, 2 connections, 1 node calls a model.'
export const isSaveOfSkilled = isSaveOf('skilled')
export const skillsOf = (page: Page) => panelOf(page).getByRole('group', { name: 'Skills', exact: true })
export const REACHES = 'What you save goes live only through a new version that is saved, evaluated and activated.'

export const NAME_RULE = 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters'

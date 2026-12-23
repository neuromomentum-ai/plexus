import type { Page } from '@playwright/test'

export const LONG = 'harbour-regulations-for-visiting-yachts-and-fishing-boats-2026-7'
export const INFORMED_VERSIONS = '/plexus/flows/informed/versions'
export const KNOWLEDGE_PAGE = '/plexus/knowledge'
export const HARBOUR_OFFICE = '/plexus/knowledge/harbour-office'
export const HARBOUR_OFFICE_EDIT = '/plexus/knowledge/harbour-office/edit'
export const NEW_KNOWLEDGE = '/plexus/knowledge/new'
export const NO_BASE = 'There is no knowledge base of that name in the library.'
export const BUTTON = 'Draft with the current documents'
export const buttonOf = (page: Page) => page.getByRole('button', { name: BUTTON, exact: true })

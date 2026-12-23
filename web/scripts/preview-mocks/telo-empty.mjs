// Telo of a new account (preview.mjs --mocks scripts/preview-mocks/telo-empty.mjs): nothing open,
// nothing closed, no entry; only this morning's check-in. Routes: /telo, /telo/novo.
import { createTelo } from './telo-story.mjs'

export default createTelo({ today: '2027-01-14', state: 'empty' })

// Telo asking "is it over?" (preview.mjs --mocks scripts/preview-mocks/telo-ask.mjs): Monday
// 18 January of the story in telo-story.mjs. The knee (id 1) has its two newest rated days at 0
// (`ask: 'painfree'`), the hamstring (id 6) has had no row for a week (`ask: 'silent'`), and the
// cold (id 2) is closed with its thread. Routes: /telo, /telo/1, /telo/6, /telo/2, /telo/proslo.
import { createTelo } from './telo-story.mjs'

export default createTelo({ today: '2027-01-18', hamstring: true })

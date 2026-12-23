// Telo with something going on (preview.mjs --mocks scripts/preview-mocks/telo.mjs): Thursday
// 14 January of the story in telo-story.mjs. The knee (id 1) is on its 11th day with a day nobody
// wrote about, a recorded 0 and today still open; the cold (id 2) is on its 6th; one note (id 3);
// an old calf (id 5) closed before rows existed. Routes worth a look: /telo, /telo/novo,
// /telo/novo/povreda, /telo/novo/bolest, /telo/novo/beleska, /telo/1, /telo/1/zapis, /telo/2/zapis,
// /telo/1/izmena, /telo/3/izmena, /telo/5, /telo/proslo, /telo/jutro.
import { createTelo } from './telo-story.mjs'

export default createTelo({ today: '2027-01-14' })

// Telo with nothing open but a history (preview.mjs --mocks scripts/preview-mocks/telo-closed.mjs):
// Tuesday 19 January of the story in telo-story.mjs. The knee (id 1) was closed for the 17th with a
// note, the cold (id 2) for the 13th, the calf (id 5) long before. Routes: /telo, /telo/1,
// /telo/1/zapis?reopen=1, /telo/proslo.
import { createTelo } from './telo-story.mjs'

export default createTelo({ today: '2027-01-19' })

// Telo after the record that came back was closed again (preview.mjs --mocks
// scripts/preview-mocks/telo-reclosed.mjs): Tuesday 19 January of the story in telo-story.mjs. The
// Achilles (id 7) was closed for the 16th, five days after it came back: its page and the closed
// list say the second stretch (12 - 16 January, five days), and the page counts its rows without
// "in N days", because the rows are of both stretches. Routes: /telo/7, /telo/proslo, /telo/7/zapis?log=<a closing's id>.
import { createTelo } from './telo-story.mjs'

export default createTelo({ today: '2027-01-19', reopened: true })

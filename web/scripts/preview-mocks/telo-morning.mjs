// Telo on a morning with yesterday still unwritten (preview.mjs --mocks
// scripts/preview-mocks/telo-morning.mjs): Tuesday 12 January of the story in telo-story.mjs. The
// knee (id 1, 9th day) and the cold (id 2, 4th day) were last rated on Sunday, so the step after
// the morning check-in has both to ask about. Routes: /telo/jutro, /checkin (saving it leads to the
// step), /telo, /telo/novo.
import { createTelo } from './telo-story.mjs'

export default createTelo({ today: '2027-01-12', unwritten: 1 })

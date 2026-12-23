// Telo before the morning check-in (preview.mjs --mocks scripts/preview-mocks/telo-inbox.mjs):
// Tuesday 12 January of the story in telo-story.mjs with today's check-in still to be written and
// yesterday unwritten, so "Za upis" has the check-in card waiting and saving it leads to the step
// after it. Routes: /telo?inbox=open (the sheet over the page), /checkin.
import { createTelo } from './telo-story.mjs'

export default createTelo({ today: '2027-01-12', unwritten: 1, morning: false })

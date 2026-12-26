// The Body page before the morning check-in (preview.mjs --mocks scripts/preview-mocks/body-inbox.mjs):
// Tuesday 12 January of the story in body-story.mjs with today's check-in still to be written and
// yesterday unwritten, so "To log" has the check-in card waiting and saving it leads to the step
// after it. Routes: /body?inbox=open (the sheet over the page), /checkin.
import { createBodyStory } from './body-story.mjs'

export default createBodyStory({ today: '2027-01-12', unwritten: 1, morning: false })

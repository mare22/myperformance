// The Body page asking "is it over?" (preview.mjs --mocks scripts/preview-mocks/body-ask.mjs): Monday
// 18 January of the story in body-story.mjs. The knee (id 1) has its two newest rated days at 0
// (`ask: 'painfree'`), the hamstring (id 6) has had no row for a week (`ask: 'silent'`), and the
// cold (id 2) is closed with its thread. Routes: /body, /body/1, /body/6, /body/2, /body/closed.
import { createBodyStory } from './body-story.mjs'

export default createBodyStory({ today: '2027-01-18', hamstring: true })

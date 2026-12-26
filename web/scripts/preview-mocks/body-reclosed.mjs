// The Body page after the record that came back was closed again (preview.mjs --mocks
// scripts/preview-mocks/body-reclosed.mjs): Tuesday 19 January of the story in body-story.mjs. The
// Achilles (id 7) was closed for the 16th, five days after it came back: its page and the closed
// list say the second stretch (12 - 16 January, five days), and the page counts its rows without
// "in N days", because the rows are of both stretches. Routes: /body/7, /body/closed, /body/7/log?log=<a closing's id>.
import { createBodyStory } from './body-story.mjs'

export default createBodyStory({ today: '2027-01-19', reopened: true })

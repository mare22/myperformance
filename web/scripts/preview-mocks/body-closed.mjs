// The Body page with nothing open but a history (preview.mjs --mocks scripts/preview-mocks/body-closed.mjs):
// Tuesday 19 January of the story in body-story.mjs. The knee (id 1) was closed for the 17th with a
// note, the cold (id 2) for the 13th, the calf (id 5) long before. Routes: /body, /body/1,
// /body/1/log?reopen=1, /body/closed.
import { createBodyStory } from './body-story.mjs'

export default createBodyStory({ today: '2027-01-19' })

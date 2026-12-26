// The Body page on a morning with yesterday still unwritten (preview.mjs --mocks
// scripts/preview-mocks/body-morning.mjs): Tuesday 12 January of the story in body-story.mjs. The
// knee (id 1, 9th day) and the cold (id 2, 4th day) were last rated on Sunday, so the step after
// the morning check-in has both to ask about. Routes: /body/morning, /checkin (saving it leads to the
// step), /body, /body/new.
import { createBodyStory } from './body-story.mjs'

export default createBodyStory({ today: '2027-01-12', unwritten: 1 })

// The Body page with something going on (preview.mjs --mocks scripts/preview-mocks/body.mjs): Thursday
// 14 January of the story in body-story.mjs. The knee (id 1) is on its 11th day with a day nobody
// wrote about, a recorded 0 and today still open; the cold (id 2) is on its 6th; one note (id 3);
// an old calf (id 5) closed before rows existed. Routes worth a look: /body, /body/new,
// /body/new/injury, /body/new/illness, /body/new/note, /body/1, /body/1/log, /body/2/log,
// /body/1/edit, /body/3/edit, /body/5, /body/closed, /body/morning.
import { createBodyStory } from './body-story.mjs'

export default createBodyStory({ today: '2027-01-14' })

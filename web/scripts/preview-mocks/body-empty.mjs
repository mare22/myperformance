// The Body page of a new account (preview.mjs --mocks scripts/preview-mocks/body-empty.mjs): nothing open,
// nothing closed, no entry; only this morning's check-in. Routes: /body, /body/new.
import { createBodyStory } from './body-story.mjs'

export default createBodyStory({ today: '2027-01-14', state: 'empty' })

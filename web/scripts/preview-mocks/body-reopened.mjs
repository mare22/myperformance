// The Body page with a record that was over and came back (preview.mjs --mocks
// scripts/preview-mocks/body-reopened.mjs): Thursday 14 January of the story in body-story.mjs,
// with the Achilles (id 7) beside the knee and the cold. It began on 8 December, was closed for the
// 12th and came back on Tuesday 12 January, so it is on the 3rd day of its second stretch: the
// card and the page say "day 3" and "since Tue 12 Jan", the thread still holds December, and the
// month it stood closed is no gap. Routes: /body, /body/7, /body/7/log.
import { createBodyStory } from './body-story.mjs'

export default createBodyStory({ today: '2027-01-14', reopened: true })

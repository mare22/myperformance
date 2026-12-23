// Telo with a record that was over and came back (preview.mjs --mocks
// scripts/preview-mocks/telo-reopened.mjs): Thursday 14 January of the story in telo-story.mjs,
// with the Achilles (id 7) beside the knee and the cold. It began on 8 December, was closed for the
// 12th and came back on Tuesday 12 January, so it is on the 3rd day of its second stretch: the
// card and the page say "3. dan" and "od uto 12. jan", the thread still holds December, and the
// month it stood closed is no gap. Routes: /telo, /telo/7, /telo/7/zapis.
import { createTelo } from './telo-story.mjs'

export default createTelo({ today: '2027-01-14', reopened: true })

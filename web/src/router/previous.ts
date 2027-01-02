/**
 * Which previous address the back arrow of a page returns to as it was left, filters and all:
 * the lists the page is opened from. Any other gives the plain list. They are written by hand
 * against the addresses of routes.ts, and one that no longer matches breaks nothing on screen, it
 * only loses the filters: scripts/test-addresses.mjs asks them about the router's own addresses.
 */

/** An activity: the feed, not another activity. */
export const beforeActivity = (address: string) => address.startsWith('/training') && !/^\/training\/\d/.test(address)

/**
 * An activity opened from the Strength page or one exercise of it (a session, a record). The
 * exercise's own arrow is a step back in the history, so the activity's is one too: a link there
 * would put the activity behind the exercise, and the two arrows would lead to each other.
 */
export const strengthBeforeActivity = (address: string) => /^\/(stats\/strength|strength\/exercises\/\d+)(\?|$)/.test(address)

/** A food: the pantry, or a recipe it is part of. */
export const beforeFood = (address: string) => /^\/nutrition\/(foods(\?|$)|recipes)/.test(address)

/** A recipe: the recipe book, or a food it is made of. */
export const beforeRecipe = (address: string) => /^\/nutrition\/(recipes(\?|$)|foods)/.test(address)

/** An injury or an illness: the Body page, the closed records, or an activity (its day block). */
export const beforeBodyEntry = (address: string) => /^\/body(\/closed)?(\?|$)/.test(address) || /^\/training\/\d+(\?|$)/.test(address)

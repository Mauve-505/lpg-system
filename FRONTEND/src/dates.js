/**
 * Date helpers shared by the UI. Kept in a plain module (no JSX) so they can be
 * unit tested with `node --test`.
 */

/** Calendar date (YYYY-MM-DD) in Asia/Manila for the given instant. */
export const manilaDate = (now = new Date()) =>
  now.toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' })

/** First day of the month containing an ISO date (YYYY-MM-DD). */
export const monthStartOf = iso => `${String(iso).slice(0, 7)}-01`

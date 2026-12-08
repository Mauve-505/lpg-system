/**
 * Pure state helpers for the address picker (`AddressFields`). Kept in a plain
 * module so the pin and pre-fill rules can be unit tested with `node --test`
 * without a browser or JSX toolchain.
 */

const hasPin = row => {
  if (row?.latitude === '' || row?.latitude == null) return false
  if (row?.longitude === '' || row?.longitude == null) return false
  const lat = Number(row.latitude)
  const lng = Number(row.longitude)
  return Number.isFinite(lat) && Number.isFinite(lng) && !(lat === 0 && lng === 0)
}

/**
 * Pin state after the customer picks a city.
 *
 * `source` is 'user' for a confirmed GPS or saved pin, 'city' for a pin that was
 * filled automatically from the city, or null when there is no pin. A user pin
 * is never replaced. An automatic pin follows the selected city and is cleared
 * when that city has no coordinates.
 */
export function cityPinAfterChange(current = {}, nextCity, source = null) {
  if (source === 'user') {
    return {
      latitude: current.latitude ?? '',
      longitude: current.longitude ?? '',
      pinSource: 'user',
    }
  }
  if (!nextCity) return { latitude: '', longitude: '', pinSource: null }
  return {
    latitude: nextCity.latitude ?? '',
    longitude: nextCity.longitude ?? '',
    pinSource: hasPin(nextCity) ? 'city' : null,
  }
}

/**
 * Adopt an externally loaded address (for example the account address that
 * resolves after the order form opens).
 *
 * Once the customer has edited anything (`dirty` is true) the external value is
 * ignored, so their input is never overwritten.
 */
export function adoptExternalAddress(state = {}, value = {}, dirty = false) {
  if (dirty) return state
  const v = value || {}
  return {
    mode: v.address && !v.city ? 'legacy' : 'structured',
    city: v.city || '',
    barangay: v.barangay || '',
    street: v.street || '',
    latitude: v.latitude ?? '',
    longitude: v.longitude ?? '',
    pinSource: hasPin(v) ? 'user' : null,
  }
}

import test from 'node:test'
import assert from 'node:assert/strict'
import { cityPinAfterChange, adoptExternalAddress } from '../src/addressLogic.js'

const zamboanga = { name: 'Zamboanga City', latitude: 6.9214, longitude: 122.079 }
const jolo = { name: 'Jolo', latitude: 6.0522, longitude: 121.0022 }
const noPin = { name: 'No Pin City' }

test('city change replaces an automatically filled pin', () => {
  const first = cityPinAfterChange({}, zamboanga, null)
  assert.deepEqual(first, { latitude: 6.9214, longitude: 122.079, pinSource: 'city' })

  const second = cityPinAfterChange(first, jolo, first.pinSource)
  assert.deepEqual(second, { latitude: 6.0522, longitude: 121.0022, pinSource: 'city' })
})

test('a confirmed user pin survives a city change', () => {
  const userPin = { latitude: 6.91, longitude: 122.07, pinSource: 'user' }
  const next = cityPinAfterChange(userPin, jolo, userPin.pinSource)
  assert.deepEqual(next, { latitude: 6.91, longitude: 122.07, pinSource: 'user' })
})

test('switching to a city without coordinates clears an automatic pin', () => {
  const automatic = { latitude: 6.9214, longitude: 122.079, pinSource: 'city' }
  assert.deepEqual(
    cityPinAfterChange(automatic, noPin, automatic.pinSource),
    { latitude: '', longitude: '', pinSource: null },
  )
})

test('an external address is adopted while the form is untouched', () => {
  const saved = adoptExternalAddress({}, {
    city: 'Zamboanga City',
    barangay: 'Baliwasan',
    street: 'Purok 1, Demo Street',
    latitude: '6.9151',
    longitude: '122.0702',
  })
  assert.equal(saved.mode, 'structured')
  assert.equal(saved.city, 'Zamboanga City')
  assert.equal(saved.barangay, 'Baliwasan')
  assert.equal(saved.street, 'Purok 1, Demo Street')
  assert.equal(saved.latitude, '6.9151')
  assert.equal(saved.longitude, '122.0702')
  assert.equal(saved.pinSource, 'user')
})

test('a legacy external address opens the legacy input', () => {
  const saved = adoptExternalAddress({}, { address: 'Old free text address' })
  assert.equal(saved.mode, 'legacy')
})

test('an external address never overwrites user edits', () => {
  const current = {
    mode: 'structured',
    city: '',
    barangay: '',
    street: 'Typed by the customer',
    latitude: '',
    longitude: '',
    pinSource: null,
  }
  const adopted = adoptExternalAddress(current, {
    city: 'Jolo', barangay: 'Tulay', street: 'Saved street', latitude: 6.0522, longitude: 121.0022,
  }, true)
  assert.equal(adopted, current)
})

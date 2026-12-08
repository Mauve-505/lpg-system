import test from 'node:test'
import assert from 'node:assert/strict'
import { manilaDate, monthStartOf } from '../src/dates.js'

test('manilaDate uses Asia/Manila across the UTC date boundary', () => {
  // 16:30 UTC is 00:30 the next day in Manila (UTC+8).
  assert.equal(manilaDate(new Date('2026-01-31T16:30:00Z')), '2026-02-01')
  assert.equal(manilaDate(new Date('2026-01-31T15:30:00Z')), '2026-01-31')
})

test('monthStartOf returns the first day of the month', () => {
  assert.equal(monthStartOf('2026-12-31'), '2026-12-01')
  assert.equal(monthStartOf('2026-02-01'), '2026-02-01')
})

test('month start follows the Manila date, not the device timezone', () => {
  // Near midnight UTC on the last day of January, Manila is already February.
  const now = new Date('2026-01-31T16:30:00Z')
  assert.equal(monthStartOf(manilaDate(now)), '2026-02-01')
})

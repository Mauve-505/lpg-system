import test from 'node:test'
import assert from 'node:assert/strict'
import { shouldNotifyUnauth } from '../src/api.js'

test('an anonymous me probe does not report an expired session', () => {
  assert.equal(shouldNotifyUnauth(401, 'me', true), false)
})

test('a 401 on me without silent still reports an expired session', () => {
  assert.equal(shouldNotifyUnauth(401, 'me'), true)
})

test('login, register and logout 401s are auth attempts, not expiries', () => {
  for (const path of ['login', 'register', 'logout', '/login']) {
    assert.equal(shouldNotifyUnauth(401, path), false, path)
  }
})

test('a 401 on a protected endpoint reports an expired session', () => {
  assert.equal(shouldNotifyUnauth(401, 'orders'), true)
  assert.equal(shouldNotifyUnauth(401, '/my/account'), true)
})

test('non-401 responses never report an expired session', () => {
  assert.equal(shouldNotifyUnauth(200, 'me'), false)
  assert.equal(shouldNotifyUnauth(403, 'orders'), false)
  assert.equal(shouldNotifyUnauth(419, 'orders'), false)
})

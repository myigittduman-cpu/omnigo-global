import test from 'node:test';
import assert from 'node:assert/strict';
import {createTabHistory} from '../public/workspace-tab-history.js';

test('home stays pinned, including after invalid selections and external array changes', () => {
  const tabs = createTabHistory();
  tabs.keys().pop();
  for (const key of ['', ' ', null, undefined, 42]) tabs.select(key);
  tabs.remove('home');
  assert.deepEqual(tabs.keys(), ['home']);
  assert.equal(tabs.current(), 'home');
  assert.equal(tabs.previous(), 'home');
  assert.equal(tabs.back(), 'home');
});

test('reselecting preserves tab order and Back consumes actual visits without closing tabs', () => {
  const tabs = createTabHistory();
  for (const key of ['orders', 'support', 'orders', 'orders']) tabs.select(key);
  assert.equal(tabs.previous(), 'support');
  assert.equal(tabs.previous(), 'support');
  assert.equal(tabs.current(), 'orders');
  assert.equal(tabs.back(), 'support');
  assert.equal(tabs.back(), 'orders');
  assert.equal(tabs.back(), 'home');
  assert.equal(tabs.back(), 'home');
  assert.deepEqual(tabs.keys(), ['home', 'orders', 'support']);
});

test('closing the active tab removes all its visits and restores the previous tab', () => {
  const tabs = createTabHistory();
  for (const key of ['orders', 'support', 'inventory', 'support']) tabs.select(key);
  assert.equal(tabs.remove('support'), 'inventory');
  assert.equal(tabs.current(), 'inventory');
  assert.equal(tabs.back(), 'orders');
  assert.equal(tabs.back(), 'home');
  assert.deepEqual(tabs.keys(), ['home', 'orders', 'inventory']);
});

test('closing a background tab coalesces adjacent visits and never steals focus', () => {
  const tabs = createTabHistory();
  for (const key of ['analytics', 'orders', 'support', 'orders']) tabs.select(key);
  for (const key of ['home', 'support', 'missing']) tabs.remove(key);
  assert.equal(tabs.current(), 'orders');
  assert.equal(tabs.back(), 'analytics');
  tabs.select('support');
  assert.deepEqual(tabs.keys(), ['home', 'analytics', 'orders', 'support']);
  assert.equal(tabs.back(), 'analytics');
});

test('home is a real visit and a reset clears all tabs and previous visits in that workspace only', () => {
  const first = createTabHistory();
  const second = createTabHistory();
  first.select('inventory');
  first.select('home');
  second.select('orders');
  assert.equal(first.back(), 'inventory');
  first.reset();
  assert.deepEqual(first.keys(), ['home']);
  assert.equal(first.current(), 'home');
  assert.equal(first.back(), 'home');
  assert.equal(second.current(), 'orders');
});

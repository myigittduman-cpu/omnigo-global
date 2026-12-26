import assert from 'node:assert/strict';
import test from 'node:test';
import { checkAccess } from './idefix-access.mjs';

test('probe sends anonymous GETs without redirects or response content', async () => {
  const calls = [];
  const result = await checkAccess(async (url, options) => {
    calls.push([url, options]);
    return new Response('private', { status: calls.length === 1 ? 200 : 401 });
  });
  assert.equal(calls.length, 3);
  for (const [url, options] of calls) {
    assert.match(url, /^https:\/\/ide-(mc|pimapi|omsapi)\.idefiks\.net\//);
    assert.equal(options.method, 'GET');
    assert.equal(options.credentials, 'omit');
    assert.equal(options.redirect, 'manual');
    assert.equal(options.headers, undefined);
    assert.ok(options.signal instanceof AbortSignal);
  }
  assert.ok(Number.isFinite(Date.parse(result.checkedAt)));
  assert.deepEqual(result, { checkedAt: result.checkedAt, panel: 200, pim: 401, oms: 401, state: 'reachable' });
});

test('blocks, redirects and network failures do not report access', async () => {
  for (const status of [503, 403, 302, 0]) {
    const result = await checkAccess(async () => {
      if (!status) throw new Error('network unavailable');
      return new Response(null, { status });
    });
    assert.equal(result.state, [503, 403].includes(status) ? 'blocked' : 'unknown');
    assert.deepEqual([result.panel, result.pim, result.oms], Array(3).fill(status));
  }
});

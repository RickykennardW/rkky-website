import test from 'node:test';
import assert from 'node:assert/strict';
import { campusRealtime } from '../../resources/js/campus-realtime.js';

test('subscribe with the session identity, coalesce signals, remove channel on teardown', async (t) => {
  const bus = new EventTarget();
  let signals = 0, removed = false, received, subscribed;
  bus.addEventListener('campus:signal', () => { signals++; });
  const originals = [globalThis.window, globalThis.document, globalThis.fetch];
  Object.assign(globalThis, { window: bus, document: { querySelector: () => ({ content: 'test-csrf' }) },
    fetch: async (url, init) => {
      assert.equal(url, '/realtime/session');
      assert.equal(init.headers['X-CSRF-TOKEN'], 'test-csrf');
      return Response.json({ access_token: 'test-identity', expires_at: Date.now() / 1000 + 3600 });
    },
  });
  const channel = {
    on(kind, filter, cb) {
      assert.equal(kind, 'postgres_changes');
      assert.deepEqual(filter, { event: 'UPDATE', schema: 'public', table: 'campusspace_status_signal' });
      received = cb; return this;
    },
    subscribe(cb) { subscribed = cb; return this; },
  };
  let identity;
  const live = campusRealtime(() => ({
    realtime: { setAuth: async (token) => { identity = token; } },
    channel: () => { assert.equal(identity, 'test-identity'); return channel; },
    removeChannel: (c) => { removed = c === channel; },
  }));
  t.after(() => {
    live.destroy();
    [globalThis.window, globalThis.document, globalThis.fetch] = originals;
  });
  live.$root = { dataset: { supabaseUrl: 'https://example.supabase.co', supabasePublishableKey: 'public-test', sessionUrl: '/realtime/session' } };
  await live.subscribeToChanges();
  subscribed('SUBSCRIBED'); assert.equal(live.realtimeStatus, 'connected');
  received(); received();
  await new Promise(resolve => setTimeout(resolve, 420));
  assert.equal(signals, 1);
  subscribed('CHANNEL_ERROR'); assert.equal(live.realtimeStatus, 'fallback');
  live.destroy(); assert.equal(removed, true);
});

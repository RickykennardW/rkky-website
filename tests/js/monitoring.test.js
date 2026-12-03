import test from 'node:test';
import assert from 'node:assert/strict';
import { roomMonitoring } from '../../resources/js/room-monitoring.js';

test('monitoring polls without Realtime, skips hidden tabs and cleans up timers', async (t) => {
  const originals = { document: global.document, fetch: global.fetch, setInterval: global.setInterval, clearInterval: global.clearInterval };
  t.after(() => Object.assign(global, originals));
  const timers = new Map(); const removed = []; const listeners = new Map(); let requests = 0;
  global.document = { hidden: false, addEventListener: (name, fn) => listeners.set(name, fn), removeEventListener: name => listeners.delete(name) };
  global.setInterval = (fn, delay) => { timers.set(delay, fn); return delay; };
  global.clearInterval = id => { removed.push(id); };
  global.fetch = async (url, options) => {
    assert.equal(url, '/api/monitoring'); assert.equal(options.cache, 'no-store'); requests++;
    return { ok: true, redirected: false, json: async () => ({ server_time: Date.now(), timezone: 'Asia/Jakarta', rooms: [] }) };
  };
  const monitoring = roomMonitoring(); monitoring.$root = { dataset: { url: '/api/monitoring' } };
  monitoring.init();
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(requests, 1); assert.equal(monitoring.realtimeStatus, 'fallback');
  timers.get(45000)(); await new Promise(resolve => setImmediate(resolve));
  assert.equal(requests, 2);
  document.hidden = true; timers.get(45000)();
  assert.equal(requests, 2);
  document.hidden = false; listeners.get('visibilitychange')(); await new Promise(resolve => setImmediate(resolve));
  assert.equal(requests, 3);
  monitoring.destroy();
  assert.deepEqual(removed.sort((a,b) => a-b), [1000, 45000]); assert.equal(listeners.size, 0);
});

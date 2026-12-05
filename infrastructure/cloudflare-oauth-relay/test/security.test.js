import assert from 'node:assert/strict';
import test from 'node:test';
import { webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import worker, { OAuthTransaction, validateCreateBody } from '../src/index.js';

if (!globalThis.crypto) globalThis.crypto = webcrypto;
const limiterNames = ['CREATE_IP_RATE_LIMITER', 'CREATE_BURST_RATE_LIMITER', 'POLL_RATE_LIMITER', 'RELAY_IP_RATE_LIMITER', 'RELAY_BURST_RATE_LIMITER'];
const body = { protocol_version: 1, code_challenge_method: 'S256', code_challenge: 'a'.repeat(43) };
function environment() {
  const env = {
    CLOUDFLARE_OAUTH_CLIENT_ID: 'fixture-client',
    CLOUDFLARE_OAUTH_SCOPES: 'zone.read zone-transform-rules.write cache-settings.write',
    CLOUDFLARE_OAUTH_REDIRECT_URI: 'https://connect.cybermaps.dev/cloudflare/callback',
    RATE_LIMIT_SECRET: 'x'.repeat(32),
    calls: [],
  };
  for (const name of limiterNames) env[name] = { limit: async () => ({ success: true }) };
  env.OAUTH_TRANSACTIONS = {
    idFromName: id => id,
    get: id => ({ fetch: async () => {
      env.calls.push(id);
      return new Response('{"status":"created"}', { status: id === '__active_leases__' ? 200 : 201 });
    } }),
  };
  return env;
}
function request(value, headers = {}) {
  return new Request('https://relay.test/v1/cloudflare/transactions', {
    method: 'POST', headers: { 'Content-Type': 'application/json', ...headers },
    body: typeof value === 'string' ? value : JSON.stringify(value),
  });
}

test('every required binding fails closed before any Durable Object use', async () => {
  for (const name of [...limiterNames, 'OAUTH_TRANSACTIONS']) {
    const env = environment();
    delete env[name];
    const response = await worker.fetch(request(body), env);
    assert.equal(response.status, 503, name);
    assert.deepEqual(env.calls, []);
    const health = await (await worker.fetch(new Request('https://relay.test/health'), env)).json();
    assert.equal(health.status, 'degraded');
    assert.deepEqual(health.controls, []);
  }
});

test('create schema rejects extra keys, arrays, wrong types and non-S256 lengths', async () => {
  for (const invalid of [{ ...body, unexpected: { nested: true } }, [body], { ...body, protocol_version: '1' }, { ...body, code_challenge: 'a'.repeat(44) }, null]) {
    assert.equal(validateCreateBody(invalid), false);
    const env = environment();
    assert.equal((await worker.fetch(request(invalid), env)).status, 400);
    assert.deepEqual(env.calls, []);
  }
  assert.equal((await worker.fetch(request(body), environment())).status, 201);
});

test('chunked bodies stop reading at the byte bound and cancel the stream', async () => {
  let read = 0;
  let cancelled = false;
  const stream = new ReadableStream({
    pull(controller) { read += 1024; controller.enqueue(new Uint8Array(1024)); },
    cancel() { cancelled = true; },
  }, { highWaterMark: 0 });
  const incoming = new Request('https://relay.test/v1/cloudflare/transactions', {
    method: 'POST', headers: { 'Content-Type': 'application/json' }, body: stream, duplex: 'half',
  });
  const env = environment();
  const response = await worker.fetch(incoming, env);
  assert.equal(response.status, 400);
  assert.equal((await response.json()).error, 'request_too_large');
  assert.equal(cancelled, true);
  assert.equal(read, 3072);
  assert.deepEqual(env.calls, []);
});

test('raw-byte length, media type and malformed JSON are enforced', async () => {
  for (const [value, headers] of [
    [JSON.stringify(body) + ' '.repeat(2048), {}],
    [JSON.stringify(body) + 'é'.repeat(1000), {}],
    [body, { 'Content-Type': 'application/jsonp' }],
    [body, { 'Content-Length': '-1' }],
    ['{not json}', {}],
  ]) {
    const env = environment();
    assert.equal((await worker.fetch(request(value, headers), env)).status, 400);
    assert.deepEqual(env.calls, []);
  }
});

function durableState() {
  const values = new Map();
  const writeCounts = { put: 0, deleteAll: 0, setAlarm: 0, deleteAlarm: 0 };
  let pending = Promise.resolve();
  let alarmAt = 0;
  return {
    values,
    writeCounts,
    get writeCount() {
      return writeCounts.put + writeCounts.deleteAll + writeCounts.setAlarm + writeCounts.deleteAlarm;
    },
    get alarmAt() { return alarmAt; },
    blockConcurrencyWhile(callback) {
      const next = pending.then(callback);
      pending = next.catch(() => {});
      return next;
    },
    storage: {
      async get(key) { return structuredClone(values.get(key)); },
      async put(key, value) { writeCounts.put++; values.set(key, structuredClone(value)); },
      async deleteAll() { writeCounts.deleteAll++; values.clear(); },
      async setAlarm(value) { writeCounts.setAlarm++; alarmAt = Number(value); },
      async deleteAlarm() { writeCounts.deleteAlarm++; alarmAt = 0; },
    },
  };
}
const internal = (path, value, secret = '') => new Request('https://transaction.internal/' + path, {
  method: 'POST', headers: { Authorization: 'Bearer ' + secret },
  body: value === undefined ? undefined : JSON.stringify(value),
});
async function transactionFixture() {
  const state = durableState();
  const transaction = new OAuthTransaction(state);
  const secret = 'test-secret';
  const hash = Buffer.from(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(secret))).toString('hex');
  await transaction.fetch(internal('create', { state: 'expected-state', secretHash: hash, expiresAt: Date.now() + 300000, maxPolls: 48 }));
  return { transaction, state, secret };
}

const uuid = value => '00000000-0000-4000-8000-' + value.toString(16).padStart(12, '0').slice(-12);
const leaseKeys = env => Object.keys(env.states.get('__active_leases__')?.values.get('leases') || {});
const consumeRequest = (transactionId, secret) => new Request('https://relay.test/v1/cloudflare/transactions/' + transactionId + '/consume', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + secret },
  body: JSON.stringify({ protocol_version: 1 }),
});
const callbackRequest = (transaction, query) => new Request(
  'https://relay.test/cloudflare/callback?state=' + encodeURIComponent(transaction.state) + '&' + query
);
async function sha256(value) {
  return Buffer.from(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(value))).toString('hex');
}
function statefulEnvironment(options = {}) {
  const env = environment();
  const states = new Map();
  const objects = new Map();
  env.states = states;
  env.OAUTH_TRANSACTIONS = {
    idFromName: id => id,
    get: id => {
      if (!objects.has(id)) {
        const state = durableState();
        states.set(id, state);
        objects.set(id, new OAuthTransaction(state));
      }
      return { fetch: async (input, init) => {
        env.calls.push(id);
        const incoming = new Request(input, init);
        const path = new URL(incoming.url).pathname;
        if (id !== '__active_leases__' && path === '/create' && options.createResponder) return options.createResponder(incoming);
        if (id === '__active_leases__' && path === '/release' && options.releaseResponder) {
          const intercepted = await options.releaseResponder(incoming);
          if (intercepted) return intercepted;
        }
        return objects.get(id).fetch(incoming);
      } };
    },
  };
  return env;
}
async function createRelayTransaction(env) {
  const response = await worker.fetch(request(body), env);
  assert.equal(response.status, 201);
  return response.json();
}
function executionContext() {
  const promises = [];
  return {
    promises,
    waitUntil(promise) { promises.push(promise); },
  };
}
async function flushExecutionContext(ctx) {
  await Promise.all(ctx.promises);
}
function deferred() {
  let resolve;
  let reject;
  const promise = new Promise((resolvePromise, rejectPromise) => {
    resolve = resolvePromise;
    reject = rejectPromise;
  });
  return { promise, resolve, reject };
}

test('serialized callbacks and consumers cannot replay or overwrite an authorization', async () => {
  const { transaction, state, secret } = await transactionFixture();
  const callbacks = await Promise.all([
    transaction.fetch(internal('callback', { state: 'expected-state', code: 'first-code' })),
    transaction.fetch(internal('callback', { state: 'expected-state', error: 'denied' })),
  ]);
  assert.deepEqual(callbacks.map(response => response.status), [200, 410]);
  const results = await Promise.all(Array.from({ length: 5 }, async () => (await transaction.fetch(internal('consume', undefined, secret))).json()));
  assert.equal(results.filter(result => result.status === 'authorized').length, 1);
  assert.equal(results.find(result => result.status === 'authorized').code, 'first-code');
  assert.equal(state.values.size, 0);
});

test('invalid state or consume secret cannot advance or delete the transaction', async () => {
  const { transaction, state } = await transactionFixture();
  assert.equal((await transaction.fetch(internal('callback', { state: 'wrong', code: 'code' }))).status, 400);
  assert.equal((await transaction.fetch(internal('consume', undefined, 'wrong'))).status, 403);
  assert.equal(state.values.get('transaction').status, 'pending');
});

test('transaction alarms still delete pre-rollout transaction storage', async () => {
  const { transaction, state } = await transactionFixture();
  await transaction.alarm();
  assert.equal(state.values.size, 0);
});

test('alarms clean up obsolete pre-rollout daily budget storage', async () => {
  const state = durableState();
  state.values.set('budget', { count: 1500, alerted: true });
  await new OAuthTransaction(state).alarm();
  assert.equal(state.values.size, 0);
});

test('active lease saturation uses the earliest live lease for Retry-After', async () => {
  const state = durableState();
  const leases = new OAuthTransaction(state);
  const first = uuid(1);
  const second = uuid(2);
  const third = uuid(3);
  const firstExpiry = Date.now() + 5000;
  const secondExpiry = Date.now() + 60000;
  const reserve = (transactionId, expiresAt) => leases.fetch(internal('reserve-lease', { transactionId, expiresAt, limit: 2 }));
  assert.equal((await reserve(first, firstExpiry)).status, 200);
  assert.equal((await reserve(second, secondExpiry)).status, 200);
  const denied = await reserve(third, Date.now() + 300000);
  assert.equal(denied.status, 429);
  const payload = await denied.json();
  assert.deepEqual(Object.keys(payload), ['error', 'reason', 'retry_after']);
  assert.equal(payload.error, 'rate_limited');
  assert.equal(payload.reason, 'active_transaction_capacity');
  assert.ok(payload.retry_after >= 1 && payload.retry_after <= 5, 'retry uses the five-second lease, not the sixty-second lease');
  assert.equal(denied.headers.get('Retry-After'), String(payload.retry_after));
  assert.deepEqual(Object.keys(state.values.get('leases')).sort(), [first, second].sort());
  assert.equal(state.values.get('leases')[first], firstExpiry);
  assert.equal(state.alarmAt, firstExpiry);
});

test('concurrent lease admissions are atomic at the configured bound', async () => {
  const state = durableState();
  const leases = new OAuthTransaction(state);
  const reserve = transactionId => leases.fetch(internal('reserve-lease', { transactionId, expiresAt: Date.now() + 300000, limit: 1 }));
  const responses = await Promise.all([reserve(uuid(4)), reserve(uuid(5))]);
  const statuses = responses.map(response => response.status).sort();
  assert.deepEqual(statuses, [200, 429]);
  assert.equal(Object.keys(state.values.get('leases')).length, 1);
});

test('expired leases are pruned before admission, including leases from before UTC midnight', async () => {
  const state = durableState();
  const leases = new OAuthTransaction(state);
  const now = new Date();
  const beforeUtcMidnight = Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate()) - 1;
  const expiredAcrossMidnight = uuid(10);
  const expiredNow = uuid(11);
  const fresh = uuid(12);
  state.values.set('leases', {
    [expiredAcrossMidnight]: beforeUtcMidnight,
    [expiredNow]: Date.now(),
  });
  const response = await leases.fetch(internal('reserve-lease', { transactionId: fresh, expiresAt: Date.now() + 300000, limit: 1 }));
  assert.equal(response.status, 200);
  assert.deepEqual(Object.keys(state.values.get('leases')), [fresh]);
});

test('a lease reserved before UTC midnight stays active across midnight until its TTL expires', async () => {
  const realNow = Date.now;
  const state = durableState();
  const leases = new OAuthTransaction(state);
  const midnight = Date.UTC(2026, 8, 1);
  const reservedAt = midnight - 60000;
  const expiresAt = reservedAt + 300000;
  const reserved = uuid(40);
  const waiting = uuid(41);
  const replacement = uuid(42);
  const reserve = (transactionId, leaseExpiry) => leases.fetch(internal('reserve-lease', { transactionId, expiresAt: leaseExpiry, limit: 1 }));
  try {
    Date.now = () => reservedAt;
    assert.equal((await reserve(reserved, expiresAt)).status, 200);
    Date.now = () => midnight + 60000;
    const denied = await reserve(waiting, Date.now() + 300000);
    assert.equal(denied.status, 429);
    const payload = await denied.json();
    assert.equal(payload.reason, 'active_transaction_capacity');
    assert.equal(payload.retry_after, 180);
    assert.deepEqual(Object.keys(state.values.get('leases')), [reserved]);
    Date.now = () => expiresAt;
    assert.equal((await reserve(replacement, Date.now() + 300000)).status, 200);
    assert.deepEqual(Object.keys(state.values.get('leases')), [replacement]);
  } finally {
    Date.now = realNow;
  }
});

test('the lease Durable Object alarm prunes expired leases and retains live leases', async () => {
  const state = durableState();
  const leases = new OAuthTransaction(state);
  const expired = uuid(20);
  const live = uuid(21);
  const liveExpiry = Date.now() + 60000;
  state.values.set('leases', { [expired]: Date.now() - 1, [live]: liveExpiry });
  await leases.alarm();
  assert.deepEqual(state.values.get('leases'), { [live]: liveExpiry });
  assert.equal(state.alarmAt, liveExpiry);
});

test('lease release is idempotent and restores admission capacity', async () => {
  const state = durableState();
  const leases = new OAuthTransaction(state);
  const transactionId = uuid(30);
  const expiresAt = Date.now() + 300000;
  await leases.fetch(internal('reserve-lease', { transactionId, expiresAt, limit: 1 }));
  const first = await leases.fetch(internal('release', { transactionId }));
  const writesBeforeRepeat = state.writeCount;
  const second = await leases.fetch(internal('release', { transactionId }));
  assert.equal(first.status, 200);
  assert.equal(second.status, 200);
  assert.equal((await first.json()).released, true);
  assert.equal((await second.json()).released, false);
  assert.equal(state.writeCount, writesBeforeRepeat);
  assert.deepEqual(state.values.get('leases'), {});
  assert.equal(state.alarmAt, 0);
  const replacement = uuid(31);
  assert.equal((await leases.fetch(internal('reserve-lease', { transactionId: replacement, expiresAt, limit: 1 }))).status, 200);
  const writesBeforeUnknown = state.writeCount;
  const unknown = await leases.fetch(internal('release', { transactionId: uuid(32) }));
  assert.equal(unknown.status, 200);
  assert.equal((await unknown.json()).released, false);
  assert.equal(state.writeCount, writesBeforeUnknown);
  assert.deepEqual(Object.keys(state.values.get('leases')), [replacement]);
  assert.equal(state.alarmAt, expiresAt);
});

test('successful creation preserves the v1 response contract and five-minute expiry', async () => {
  const env = statefulEnvironment();
  const before = Date.now();
  const created = await createRelayTransaction(env);
  assert.deepEqual(Object.keys(created), [
    'transaction_id', 'consume_secret', 'state', 'client_id', 'redirect_uri', 'authorization_url', 'expires_at',
  ]);
  assert.match(created.transaction_id, /^[a-f0-9-]{36}$/i);
  assert.equal(created.client_id, 'fixture-client');
  assert.equal(created.redirect_uri, 'https://connect.cybermaps.dev/cloudflare/callback');
  const expiresAt = Date.parse(created.expires_at);
  assert.ok(expiresAt >= before + 299000 && expiresAt <= Date.now() + 300000);
  assert.deepEqual(leaseKeys(env), [created.transaction_id]);
  assert.equal(env.states.get('__active_leases__').values.get('leases')[created.transaction_id], expiresAt);
});

test('unknown consume never releases a lease or writes active lease storage', async () => {
  const env = statefulEnvironment();
  env.OAUTH_TRANSACTIONS.get('__active_leases__');
  const leaseState = env.states.get('__active_leases__');
  const unknownId = uuid(123);
  env.calls.length = 0;
  const ctx = executionContext();
  const consumed = await worker.fetch(consumeRequest(unknownId, 'unknown-secret'), env, ctx);
  assert.equal(consumed.status, 200);
  assert.deepEqual(await consumed.json(), { status: 'expired' });
  assert.equal(consumed.headers.get('X-Relay-Release-Lease'), null);
  assert.equal(ctx.promises.length, 0);
  assert.equal(env.calls.filter(id => id === '__active_leases__').length, 0);
  assert.equal(leaseState.writeCount, 0);
  assert.equal(leaseState.values.has('leases'), false);
});

test('wrong-secret and already-expired consume never schedule lease release', async () => {
  const env = statefulEnvironment();
  const created = await createRelayTransaction(env);
  env.calls.length = 0;
  const wrongCtx = executionContext();
  const wrongSecret = await worker.fetch(consumeRequest(created.transaction_id, 'wrong-secret'), env, wrongCtx);
  assert.equal(wrongSecret.status, 403);
  assert.equal(wrongSecret.headers.get('X-Relay-Release-Lease'), null);
  assert.equal(wrongCtx.promises.length, 0);
  assert.equal(env.calls.filter(id => id === '__active_leases__').length, 0);
  const stored = env.states.get(created.transaction_id).values.get('transaction');
  stored.expiresAt = Date.now() - 1;
  env.states.get(created.transaction_id).values.set('transaction', stored);
  env.calls.length = 0;
  const expiredCtx = executionContext();
  const expired = await worker.fetch(consumeRequest(created.transaction_id, created.consume_secret), env, expiredCtx);
  assert.equal(expired.status, 200);
  assert.deepEqual(await expired.json(), { status: 'expired' });
  assert.equal(expired.headers.get('X-Relay-Release-Lease'), null);
  assert.equal(expiredCtx.promises.length, 0);
  assert.equal(env.calls.filter(id => id === '__active_leases__').length, 0);
  assert.deepEqual(leaseKeys(env), [created.transaction_id]);
});

test('worker admission enforces ACTIVE_TRANSACTION_LIMIT and the exact v1 capacity response', async () => {
  for (const legacyFallback of [false, true]) {
    const env = statefulEnvironment();
    if (legacyFallback) {
      delete env.ACTIVE_TRANSACTION_LIMIT;
      env.DAILY_TRANSACTION_LIMIT = '1';
    } else {
      env.ACTIVE_TRANSACTION_LIMIT = '1';
    }
    const created = await createRelayTransaction(env);
    const denied = await worker.fetch(request(body), env);
    assert.equal(denied.status, 429);
    const payload = await denied.json();
    assert.deepEqual(Object.keys(payload), ['error', 'reason', 'retry_after']);
    assert.equal(payload.error, 'rate_limited');
    assert.equal(payload.reason, 'active_transaction_capacity');
    assert.ok(payload.retry_after >= 1 && payload.retry_after <= 300);
    assert.equal(denied.headers.get('Retry-After'), String(payload.retry_after));
    assert.deepEqual(leaseKeys(env), [created.transaction_id]);
  }
});

test('ACTIVE_TRANSACTION_LIMIT takes precedence over the legacy fallback', async () => {
  const env = statefulEnvironment();
  env.ACTIVE_TRANSACTION_LIMIT = '2';
  env.DAILY_TRANSACTION_LIMIT = '1';
  await createRelayTransaction(env);
  await createRelayTransaction(env);
  assert.equal(leaseKeys(env).length, 2);
});

test('transaction creation failure or throw releases the reserved lease', async () => {
  for (const mode of ['response', 'throw']) {
    const env = statefulEnvironment({ createResponder: () => {
      if (mode === 'throw') throw new Error('durable object failure');
      return new Response('{"error":"create_failed"}', { status: 500 });
    } });
    const response = await worker.fetch(request(body), env);
    assert.equal(response.status, 502);
    assert.deepEqual((await response.json()).error, 'transaction_creation_failed');
    assert.deepEqual(leaseKeys(env), [], mode);
  }
});

test('callback denial releases the lease while the denied outcome remains consumable once', async () => {
  const env = statefulEnvironment();
  const created = await createRelayTransaction(env);
  assert.deepEqual(leaseKeys(env), [created.transaction_id]);
  const callbackCtx = executionContext();
  const callback = await worker.fetch(callbackRequest(created, 'error=access_denied'), env, callbackCtx);
  assert.equal(callback.status, 200);
  assert.equal(callbackCtx.promises.length, 1);
  await flushExecutionContext(callbackCtx);
  assert.deepEqual(leaseKeys(env), []);
  const consumeCtx = executionContext();
  const consumed = await worker.fetch(consumeRequest(created.transaction_id, created.consume_secret), env, consumeCtx);
  assert.equal(consumed.status, 200);
  const outcome = await consumed.json();
  assert.equal(outcome.status, 'denied');
  assert.equal(outcome.state, created.state);
  await flushExecutionContext(consumeCtx);
  env.calls.length = 0;
  const leaseWritesBeforeReplay = env.states.get('__active_leases__').writeCount;
  const replayCtx = executionContext();
  const replay = await worker.fetch(consumeRequest(created.transaction_id, created.consume_secret), env, replayCtx);
  assert.equal((await replay.json()).status, 'expired');
  assert.equal(replay.headers.get('X-Relay-Release-Lease'), null);
  assert.equal(replayCtx.promises.length, 0);
  assert.equal(env.calls.filter(id => id === '__active_leases__').length, 0);
  assert.equal(env.states.get('__active_leases__').writeCount, leaseWritesBeforeReplay);
  await flushExecutionContext(replayCtx);
});

test('denied consume also releases a lease missed by callback cleanup', async () => {
  const env = statefulEnvironment();
  const created = await createRelayTransaction(env);
  const stored = env.states.get(created.transaction_id).values.get('transaction');
  stored.status = 'denied';
  env.states.get(created.transaction_id).values.set('transaction', stored);
  const ctx = executionContext();
  const consumed = await worker.fetch(consumeRequest(created.transaction_id, created.consume_secret), env, ctx);
  assert.equal((await consumed.json()).status, 'denied');
  assert.equal(ctx.promises.length, 1);
  await flushExecutionContext(ctx);
  assert.deepEqual(leaseKeys(env), []);
});

test('authorized consume releases the lease after delivering the one-time code', async () => {
  const env = statefulEnvironment();
  const created = await createRelayTransaction(env);
  const callback = await worker.fetch(callbackRequest(created, 'code=authorization-code'), env);
  assert.equal(callback.status, 200);
  assert.deepEqual(leaseKeys(env), [created.transaction_id]);
  const ctx = executionContext();
  const consumed = await worker.fetch(consumeRequest(created.transaction_id, created.consume_secret), env, ctx);
  assert.equal(consumed.status, 200);
  const outcome = await consumed.json();
  assert.equal(outcome.status, 'authorized');
  assert.equal(outcome.code, 'authorization-code');
  assert.equal(outcome.state, created.state);
  assert.equal(consumed.headers.get('X-Relay-Release-Lease'), null);
  assert.equal(ctx.promises.length, 1);
  await flushExecutionContext(ctx);
  assert.deepEqual(leaseKeys(env), []);
});

test('a stalled lease release never blocks one-time authorized consume delivery', async () => {
  const releaseStarted = deferred();
  const releaseOpen = deferred();
  const env = statefulEnvironment({
    releaseResponder: async () => {
      releaseStarted.resolve();
      await releaseOpen.promise;
    },
  });
  const created = await createRelayTransaction(env);
  const callback = await worker.fetch(callbackRequest(created, 'code=authorization-code'), env);
  assert.equal(callback.status, 200);
  const ctx = executionContext();
  let timeout;
  const consumePromise = worker.fetch(consumeRequest(created.transaction_id, created.consume_secret), env, ctx);
  const consumed = await Promise.race([
    consumePromise,
    new Promise((resolve, reject) => {
      timeout = setTimeout(() => reject(new Error('consume blocked on lease release')), 100);
    }),
  ]).finally(() => clearTimeout(timeout));
  assert.equal(consumed.status, 200);
  const outcome = await consumed.json();
  assert.equal(outcome.status, 'authorized');
  assert.equal(outcome.code, 'authorization-code');
  assert.equal(outcome.state, created.state);
  await releaseStarted.promise;
  assert.equal(ctx.promises.length, 1);
  assert.deepEqual(leaseKeys(env), [created.transaction_id]);
  releaseOpen.resolve();
  await flushExecutionContext(ctx);
  assert.deepEqual(leaseKeys(env), []);
});

test('poll exhaustion deletes the transaction and releases the lease', async () => {
  const env = statefulEnvironment();
  env.MAX_TRANSACTION_POLLS = '1';
  const created = await createRelayTransaction(env);
  const first = await worker.fetch(consumeRequest(created.transaction_id, created.consume_secret), env);
  assert.equal((await first.json()).status, 'pending');
  assert.equal(first.headers.get('Retry-After'), '2');
  assert.deepEqual(leaseKeys(env), [created.transaction_id]);
  const ctx = executionContext();
  const exhausted = await worker.fetch(consumeRequest(created.transaction_id, created.consume_secret), env, ctx);
  assert.equal((await exhausted.json()).status, 'expired');
  assert.equal(env.states.get(created.transaction_id).values.size, 0);
  assert.equal(ctx.promises.length, 1);
  await flushExecutionContext(ctx);
  assert.deepEqual(leaseKeys(env), []);
});

test('pre-rollout v1 transactions remain consumable without a lease reservation', async () => {
  const env = statefulEnvironment();
  const transactionId = uuid(99);
  const secret = 'legacy-consume-secret';
  const state = transactionId + '.' + 'l'.repeat(43);
  env.OAUTH_TRANSACTIONS.get(transactionId);
  env.states.get(transactionId).values.set('transaction', {
    state,
    secretHash: await sha256(secret),
    expiresAt: Date.now() + 300000,
    maxPolls: 48,
    status: 'authorized',
    code: 'legacy-authorized-code',
    pollCount: 4,
    nextPollAt: 0,
  });
  const ctx = executionContext();
  const consumed = await worker.fetch(consumeRequest(transactionId, secret), env, ctx);
  assert.equal(consumed.status, 200);
  const outcome = await consumed.json();
  assert.equal(outcome.status, 'authorized');
  assert.equal(outcome.state, state);
  assert.equal(outcome.code, 'legacy-authorized-code');
  assert.equal(env.states.get(transactionId).values.size, 0);
  await flushExecutionContext(ctx);
  assert.deepEqual(leaseKeys(env), []);
});

test('health keeps the v1 shape and truthfully reports active lease capacity', async () => {
  const response = await worker.fetch(new Request('https://relay.test/health'), environment());
  assert.equal(response.status, 200);
  const health = await response.json();
  assert.deepEqual(Object.keys(health), ['status', 'protocol_version', 'controls']);
  assert.equal(health.status, 'ok');
  assert.equal(health.protocol_version, 1);
  assert.ok(health.controls.includes('active_transaction_capacity'));
  assert.ok(!health.controls.includes('daily_budget'));
});

test('example and production config disable invocation URL logs and declare all controls', () => {
  for (const file of ['wrangler.toml', 'wrangler.toml.example']) {
    const config = readFileSync(new URL('../' + file, import.meta.url), 'utf8');
    assert.match(config, /\[observability\.logs\]\s+invocation_logs = false/);
    assert.match(config, /ACTIVE_TRANSACTION_LIMIT = "1500"/);
    for (const name of limiterNames) assert.ok(config.includes('name = "' + name + '"'));
  }
});

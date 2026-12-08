import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHttpClient, ApiError } from '../src/core/http/client.js';

function jsonResponse(status, body) {
  return {
    status,
    ok: status >= 200 && status < 300,
    json: async () => {
      if (body === undefined) {
        throw new SyntaxError('no body');
      }
      return body;
    },
  };
}

function client(response, extra = {}) {
  const requests = [];
  const http = createHttpClient({
    getCsrfToken: () => 'token-123',
    fetchImpl: async (url, init) => {
      requests.push({ url, init });
      return response;
    },
    ...extra,
  });
  return { http, requests };
}

test('GET unwraps data and sends no CSRF header', async () => {
  const { http, requests } = client(jsonResponse(200, { data: { id: 1 } }));

  assert.deepEqual(await http.get('/api/school'), { id: 1 });
  assert.equal(requests[0].init.method, 'GET');
  assert.equal(requests[0].init.credentials, 'same-origin');
  assert.equal(requests[0].init.headers['X-CSRF-Token'], undefined);
});

test('POST sends JSON and the CSRF token', async () => {
  const { http, requests } = client(jsonResponse(200, { data: null }));

  await http.post('/api/arena/matches', { format: '1x1' });

  const { init } = requests[0];
  assert.equal(init.method, 'POST');
  assert.equal(init.headers['X-CSRF-Token'], 'token-123');
  assert.equal(init.headers['Content-Type'], 'application/json');
  assert.equal(init.body, JSON.stringify({ format: '1x1' }));
});

test('error responses become ApiError with code, message, and fields', async () => {
  const { http } = client(jsonResponse(422, {
    error: { code: 'validation_failed', message: 'Invalid.', fields: { format: 'Choose a format.' } },
  }));

  await assert.rejects(http.post('/api/x', {}), (error) => {
    assert.ok(error instanceof ApiError);
    assert.equal(error.status, 422);
    assert.equal(error.code, 'validation_failed');
    assert.equal(error.message, 'Invalid.');
    assert.deepEqual(error.fields, { format: 'Choose a format.' });
    return true;
  });
});

test('401 calls onUnauthenticated', async () => {
  let called = false;
  const { http } = client(
    jsonResponse(401, { error: { code: 'unauthenticated', message: 'You must be logged in.' } }),
    { onUnauthenticated: () => { called = true; } },
  );

  await assert.rejects(http.get('/api/school'), ApiError);
  assert.equal(called, true);
});

test('non-JSON error bodies still produce a readable error', async () => {
  const { http } = client(jsonResponse(502, undefined));

  await assert.rejects(http.get('/api/school'), (error) => {
    assert.equal(error.status, 502);
    assert.equal(error.code, 'http_error');
    return true;
  });
});

test('network failures become ApiError with status 0', async () => {
  const http = createHttpClient({
    getCsrfToken: () => '',
    fetchImpl: async () => { throw new TypeError('Failed to fetch'); },
  });

  await assert.rejects(http.get('/api/school'), (error) => {
    assert.equal(error.status, 0);
    assert.equal(error.code, 'network_error');
    return true;
  });
});

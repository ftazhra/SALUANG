import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(
  new URL('../../public/js/guru-materi.js', import.meta.url),
  'utf8'
).replace(/\r\n/g, '\n');
const messagesSource = readFileSync(
  new URL('../../public/js/saluang-user-messages.js', import.meta.url),
  'utf8'
).replace(/\r\n/g, '\n');
const messageWindow = {};
vm.runInNewContext(messagesSource, { window: messageWindow });
const apiStart = source.indexOf('  function apiRequestPath(url) {');
const apiEnd = source.indexOf('  // ========================================================\n  // 02. UTILITAS', apiStart);
assert.notEqual(apiStart, -1, 'API helper must remain in guru-materi.js');
assert.notEqual(apiEnd, -1, 'API helper section must have a clear boundary');
const apiSource = source.slice(apiStart, apiEnd);

function createApi(responseOrError) {
  const context = {
    URL,
    FormData: class FormData {},
    csrf: '',
    window: {
      location: {
        href: 'https://saluang.test/guru/dashboard',
      },
      SaluangMessages: messageWindow.SaluangMessages,
      console: { error() {} },
    },
    fetch: async () => {
      if (responseOrError instanceof Error) throw responseOrError;
      return responseOrError;
    },
  };
  vm.runInNewContext(`${apiSource}\nthis.testApi = api;`, context);
  return context.testApi;
}

function response({
  status = 200,
  body = '{}',
  contentType = 'application/json',
  url = 'https://saluang.test/guru/chapters',
  redirected = false,
} = {}) {
  return {
    ok: status >= 200 && status < 300,
    status,
    url,
    redirected,
    headers: {
      get(name) {
        return name.toLowerCase() === 'content-type' ? contentType : null;
      },
    },
    text: async () => body,
  };
}

test('parses valid JSON API responses', async () => {
  const api = createApi(response({ body: '{"chapters":[]}' }));
  assert.equal(
    JSON.stringify(await api('/guru/chapters')),
    JSON.stringify({ chapters: [] })
  );
});

test('shows localized validation guidance without HTTP or endpoint details', async () => {
  const api = createApi(response({
    status: 422,
    body: JSON.stringify({
      message: 'Data tidak valid.',
      errors: { pertanyaan_pemantik: ['Pertanyaan pemantik hanya boleh berisi satu pertanyaan.'] },
    }),
  }));
  await assert.rejects(api('/guru/chapters', 'POST', {}), error => {
    assert.equal(error.message, 'Mohon tuliskan satu pertanyaan pemantik saja.');
    assert.doesNotMatch(error.message, /HTTP|\/guru\/|POST/);
    return true;
  });
});

test('shows a friendly permission message for an HTML 403 redirect', async () => {
  const api = createApi(response({
    status: 403,
    body: '<html>hosting-secret-response</html>',
    contentType: 'text/html; charset=UTF-8',
    url: 'https://errors.infinityfree.net/errors/403/',
    redirected: true,
  }));
  await assert.rejects(api('/guru/chapters'), error => {
    assert.equal(
      error.message,
      'Maaf, akun Anda belum memiliki izin untuk mengakses fitur ini.'
    );
    assert.doesNotMatch(error.message, /hosting-secret-response/);
    assert.doesNotMatch(error.message, /HTTP|\/guru\/|Content-Type|infinityfree/);
    return true;
  });
});

test('reports login redirects and expired-session statuses distinctly', async () => {
  const redirectedApi = createApi(response({
    body: '<html>login</html>',
    contentType: 'text/html',
    url: 'https://saluang.test/masuk',
    redirected: true,
  }));
  await assert.rejects(redirectedApi('/guru/chapters'), /Sesi Anda berakhir/);

  const expiredApi = createApi(response({
    status: 419,
    body: '<html>expired</html>',
    contentType: 'text/html',
  }));
  await assert.rejects(expiredApi('/guru/chapters'), /Sesi Anda berakhir/);
});

test('shows friendly load/save guidance for malformed JSON and content types', async () => {
  const malformedApi = createApi(response({
    status: 500,
    body: '<html>server-error</html>',
    contentType: 'application/json',
  }));
  await assert.rejects(
    malformedApi('/guru/chapters'),
    /Terjadi kendala pada layanan/
  );

  const contentTypeApi = createApi(response({
    body: '{"chapters":[]}',
    contentType: 'text/plain',
  }));
  await assert.rejects(
    contentTypeApi('/guru/chapters'),
    /Materi belum dapat dimuat/
  );
});

test('shows connection guidance without exposing route or network error details', async () => {
  const api = createApi(new Error('offline'));
  await assert.rejects(api('/guru/chapters'), error => {
    assert.equal(
      error.message,
      'Koneksi bermasalah. Periksa jaringan Anda, lalu coba kembali.'
    );
    assert.doesNotMatch(error.message, /offline|GET|\/guru\//);
    return true;
  });
});

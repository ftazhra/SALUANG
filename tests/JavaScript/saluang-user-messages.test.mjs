import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(
    new URL('../../public/js/saluang-user-messages.js', import.meta.url),
    'utf8'
).replace(/\r\n/g, '\n');
const window = {};
vm.runInNewContext(source, { window });
const clean = window.SaluangMessages.clean;

test('maps HTTP and session failures to user-friendly Indonesian', () => {
    assert.equal(
        clean('Akses ditolak untuk GET /guru/chapters (HTTP 403).'),
        'Maaf, akun Anda belum memiliki izin untuk mengakses fitur ini.'
    );
    assert.equal(
        clean('Gagal (HTTP 419).'),
        'Sesi Anda berakhir. Silakan masuk kembali.'
    );
});

test('preserves useful validation guidance and localizes the prompt rule', () => {
    assert.equal(clean('Judul Bab wajib diisi.'), 'Judul Bab wajib diisi.');
    assert.equal(
        clean('Pertanyaan pemantik hanya boleh berisi satu pertanyaan.'),
        'Mohon tuliskan satu pertanyaan pemantik saja.'
    );
    assert.equal(
        clean('Validasi gagal untuk POST /guru/chapters/3 (HTTP 422): Judul Bab wajib diisi.'),
        'Judul Bab wajib diisi.'
    );
});

test('hides technical responses and offers a retry action', () => {
    for (const technical of [
        'SQLSTATE[HY000]: exception in /vendor/laravel/framework.php:42',
        'RuntimeException: request failed in C:\\xampp\\htdocs\\app\\Http\\Controller.php:42',
        'SQL syntax error in query'
    ]) {
        const message = clean(technical);
        assert.equal(
            message,
            'Permintaan belum dapat diproses. Silakan coba kembali.'
        );
        assert.doesNotMatch(message, /SQLSTATE|vendor|\.php|RuntimeException|C:\\/);
    }
});

test('translates connection failures without exposing browser details', () => {
    assert.equal(
        clean('Failed to fetch'),
        'Koneksi bermasalah. Periksa jaringan Anda, lalu coba kembali.'
    );
});

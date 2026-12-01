(function () {
    'use strict';

    const defaultFallback = 'Permintaan belum dapat diproses. Silakan coba kembali.';
    const technicalMessage = /(?:\bHTTP\s*\d{3}\b|content-type\s*:|(?:GET|POST|PUT|PATCH|DELETE|OPTIONS)\s+\/|\bSQL(?:STATE| syntax| error)\b|(?:[A-Za-z_][A-Za-z0-9_]*Exception|TypeError|ReferenceError|SyntaxError)|(?:App|Illuminate|Symfony)\\|stack trace|\.php(?::\d+)?|\/vendor\/|\b[A-Z]:\\|\/var\/www\/|uncaught\s+\w+|errorException|fatal error|call to (?:undefined|a member function)|undefined (?:variable|array key)|target class \[|route \[[^\]]+\] not defined|\bJSON\b.*(?:valid|parse|respons)|respons server (?:tidak )?valid)/i;

    function clean(value, fallback = defaultFallback) {
        const message = value instanceof Error
            ? value.message
            : String(value ?? '').trim();
        if (!message) return fallback;

        if (/pertanyaan pemantik hanya boleh berisi satu pertanyaan/i.test(message)) {
            return 'Mohon tuliskan satu pertanyaan pemantik saja.';
        }
        if (/(?:failed to fetch|networkerror|load failed|koneksi gagal|aborterror)/i.test(message)) {
            return 'Koneksi bermasalah. Periksa jaringan Anda, lalu coba kembali.';
        }

        const statusMatch = message.match(/\bHTTP\s*(\d{3})\b/i);
        const status = statusMatch ? Number(statusMatch[1]) : null;
        if (status === 401 || status === 419 || /\bunauthenticated\b/i.test(message)) {
            return 'Sesi Anda berakhir. Silakan masuk kembali.';
        }
        if (status === 403 || /this action is unauthorized/i.test(message)) {
            return 'Maaf, akun Anda belum memiliki izin untuk mengakses fitur ini.';
        }
        if (status === 404 || /no query results for model/i.test(message)) {
            return 'Data yang dicari tidak ditemukan.';
        }
        if (status === 413) {
            return 'Berkas terlalu besar atau tidak dapat diunggah. Periksa kembali berkas yang dipilih.';
        }
        if (status === 422) {
            const validation = message.match(/\bHTTP\s*422\b[^:]*:\s*([\s\S]+)$/i)?.[1]?.trim();
            if (validation && !technicalMessage.test(validation)) {
                return clean(validation, 'Periksa kembali data yang dimasukkan.');
            }
            if (/pertanyaan pemantik hanya boleh berisi satu pertanyaan/i.test(message)) {
                return 'Mohon tuliskan satu pertanyaan pemantik saja.';
            }
            return 'Periksa kembali data yang dimasukkan.';
        }
        if (status === 429) {
            return 'Terlalu banyak percobaan dalam waktu singkat. Silakan tunggu sebentar, lalu coba kembali.';
        }
        if (status !== null && status >= 500) {
            return 'Terjadi kendala pada layanan. Silakan coba kembali beberapa saat lagi.';
        }
        if (technicalMessage.test(message)) {
            return fallback;
        }
        if (/^(?:the given data was invalid|validation failed)\.?$/i.test(message)) {
            return 'Periksa kembali data yang dimasukkan.';
        }

        return message;
    }

    window.SaluangMessages = Object.freeze({ clean });
})();

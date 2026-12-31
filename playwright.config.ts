import { defineConfig } from '@playwright/test';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

/**
 * Origin satu-satunya yang diizinkan untuk browser QA development.
 *
 * Nilai PRIME_QA_BASE_URL yang menunjuk origin lain ditolak sebelum
 * browser dibuka, sebelum credential diisi, dan sebelum form POST login
 * dapat mengirim credential ke environment yang salah.
 */
const ROOT_BASE_URL = 'https://prime-google.test';

const requestedBaseURL = process.env.PRIME_QA_BASE_URL;

if (
    requestedBaseURL !== undefined
    && requestedBaseURL !== ROOT_BASE_URL
) {
    throw new Error('Browser QA hanya diizinkan pada PRIME development root.');
}

/**
 * Direktori penyimpanan authentication state Playwright khusus root.
 *
 * State berisi cookie sesi PRIME sehingga tidak boleh berada di dalam
 * repository atau folder yang tersinkronisasi. Default berada di luar
 * repository pada subfolder development khusus root agar tidak bercampur
 * state environment lain; PRIME_QA_AUTH_DIR hanya dapat mengarahkannya ke
 * lokasi privat lain yang tetap diperiksa oleh auth setup.
 */
const authDir = process.env.PRIME_QA_AUTH_DIR
    ?? join(tmpdir(), 'prime-google-browser-auth', 'development');

const adminState = join(authDir, 'admin.json');
const operatorState = join(authDir, 'operator.json');

export default defineConfig({
    testDir: './tests/Browser',
    fullyParallel: false,
    workers: 1,
    retries: 0,
    reporter: 'list',
    use: {
        baseURL: ROOT_BASE_URL,
        browserName: 'chromium',
        // Bukti visual dan trace dinonaktifkan untuk seluruh suite QA role
        // agar credential dan cookie tidak pernah tersimpan sebagai sisa
        // artefak pengujian.
        trace: 'off',
        screenshot: 'off',
        video: 'off',
    },
    projects: [
        {
            name: 'setup',
            testMatch: /auth\.setup\.ts/,
        },
        {
            name: 'admin',
            testMatch: /admin\.spec\.ts/,
            dependencies: ['setup'],
            use: {
                storageState: adminState,
            },
        },
        {
            name: 'operator',
            testMatch: /operator\.spec\.ts/,
            dependencies: ['setup'],
            use: {
                storageState: operatorState,
            },
        },
        {
            name: 'authorization',
            testMatch: /authorization\.spec\.ts/,
        },
        {
            name: 'login',
            testMatch: /login\.spec\.ts/,
        },
    ],
});

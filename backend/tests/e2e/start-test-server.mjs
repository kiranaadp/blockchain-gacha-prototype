import { execFileSync, spawn } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const backendDir = process.cwd();
const dbPath = path.join(backendDir, 'database', 'playwright.sqlite');

if (fs.existsSync(dbPath)) {
    fs.unlinkSync(dbPath);
}
fs.writeFileSync(dbPath, '');

const env = {
    ...process.env,
    APP_ENV: 'testing',
    APP_DEBUG: 'true',
    APP_URL: 'http://127.0.0.1:8011',
    SANCTUM_STATEFUL_DOMAINS: '127.0.0.1:8011,localhost:8011',
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: dbPath,
    SESSION_DRIVER: 'file',
    CACHE_STORE: 'file',
    QUEUE_CONNECTION: 'sync',
};

execFileSync('php', ['artisan', 'migrate:fresh', '--seed', '--seeder=PrototypeSeeder', '--force'], {
    cwd: backendDir,
    env,
    stdio: 'inherit',
});

const server = spawn('php', ['artisan', 'serve', '--host=127.0.0.1', '--port=8011'], {
    cwd: backendDir,
    env,
    stdio: 'inherit',
});

const shutdown = () => {
    server.kill('SIGTERM');
    process.exit(0);
};
process.on('SIGINT', shutdown);
process.on('SIGTERM', shutdown);

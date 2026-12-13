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
    APP_KEY: process.env.APP_KEY || 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    APP_URL: 'http://127.0.0.1:8011',
    SANCTUM_STATEFUL_DOMAINS: '127.0.0.1:8011,localhost:8011',
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: dbPath,
    SESSION_DRIVER: 'file',
    CACHE_STORE: 'file',
    QUEUE_CONNECTION: 'sync',
    CHAIN_ID: '84532',
    GACHA_CONTRACT_ADDRESS: '0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281',
    // Deterministic Hardhat test-only backend signer key (never used in production)
    BACKEND_SIGNER_KEY: '0x5de4111afa1a4b94908f83103eb1f1706367c2e68ca870fc3fb9a804cdab365a',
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
    try {
        server.kill('SIGTERM');
    } catch {
        // ignore if already stopped
    }
    process.exit(0);
};
process.on('SIGINT', shutdown);
process.on('SIGTERM', shutdown);

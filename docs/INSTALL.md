# Local development with Compose

This is a local/self-hosted development stack, not a production deployment recipe. The PHP development server binds to host loopback only. No DB or Redis host ports are exposed. A production web server/TLS and secret management must be configured before public deployment.

1. Copy .env.example to .env and set a strong random DB_PASSWORD and APP_KEY (base64: followed by a base64-encoded random 32-byte value, e.g. openssl rand -base64 32). Keep .env private.
2. Run docker compose build (requires committed Composer and npm lockfiles), docker compose up -d db redis.
3. Run docker compose run --rm web php artisan migrate --force.
4. Run docker compose run --rm web php artisan alarmer:install. This is a one-time console-only owner setup. Registration is not exposed.
5. Run docker compose up -d. Visit http://localhost:8000/login. /up is liveness; /ready checks database and Redis connectivity.
6. To provision a second user: docker compose run --rm web php artisan alarmer:user:create; assign the user to the workspace from the owner panel.
7. For development CI: composer install, npm ci, npm run typecheck, npm run build, composer test, composer lint, composer analyse. The MariaDB integration job uses an isolated disposable test database, never a production database.

Horizon is managed via CLI for now; its system-wide dashboard is denied by default. Keep Redis internal to a trusted network. Migrations are explicit and must finish before web/worker/scheduler startup. For a production release use a real web server and shared app key across replicas, secure cookies, database/Redis backups, TLS and operational monitoring.

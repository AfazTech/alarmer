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

## P1 alert delivery

See [P1 usage and verification](P1-STATUS.md). The scheduler relays ingress and delivery jobs every ten seconds; Horizon runs separate ingestion and delivery supervisors. Optional email requires installation-managed MAIL_MAILER=smtp, MAIL_SCHEME=smtps, MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD and MAIL_FROM_ADDRESS. Do not expose these values to workspace users. The default log mailer is treated as disabled by the email driver.

## P2 scheduled sources

Run migrations before starting the scheduler on this revision. The existing scheduler service invokes alarmer:schedules:relay every ten seconds. See [scheduled sources](SCHEDULING.md) for UI, missed-run and DST semantics. No additional services or dependencies need installation.

## Advanced P2 policy

Run migrations before starting new workers and scheduler. See [P2 status](P2-STATUS.md) for graph, grouping, recovery and template configuration. The scheduler evaluates durable policy decisions and expires alerts every ten seconds; ingestion and delivery workers remain separate. Back up before upgrading; rollback of older delivery uniqueness constraints may be impossible when repeated logical steps exist.

## Shared providers

Run migrations before starting the new code and restart Horizon workers after upgrade so the delivery-gateway supervisor is active. The scheduler routes SMS, Call and Push delivery jobs to delivery-gateway; other existing delivery jobs keep the delivery queue. See PROVIDERS.md.

## P3 contacts, callbacks and verification

Run migrations before starting this revision. Restart Horizon and scheduler. Configure public HTTPS APP_URL before sending signed acknowledgement links. Use the explicit test-send UI only with an authorized recipient and working provider credentials. See P3-STATUS.md and INBOUND.md.

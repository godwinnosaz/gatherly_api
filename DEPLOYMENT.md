# Gatherly API — Production Deployment Preparation

## Package layout

The release is designed for the API subdomain `https://apiv.gatherly.com.ng` on cPanel/Apache with PHP 8.3, `mod_rewrite`, and the PHP extensions required by the application. The project root `.htaccess` forwards requests to `public/`; `public/.htaccess` routes API paths to `public/index.php`.

## Before upload

1. Back up the current API files and database independently.
2. Create a dedicated cPanel MariaDB database and database user. Grant that user only the privileges needed by the application and approved migrations.
3. Upload/extract the release into the API subdomain's document root. Keep the `app/` directory outside the web document root if the host permits setting the subdomain document root to the project's `public/` directory. If using the supplied project-root rewrite layout, retain both `.htaccess` files and confirm that direct requests to `/app/`, `/scripts/`, and `/app/config/` are not served as source files.
4. Copy `app/config/local.php.example` to `app/config/local.php` and replace every `REPLACE_...` placeholder. The completed `local.php` is host-specific and must never be committed or included in a release archive.
5. Set the API subdomain to PHP 8.3 in cPanel MultiPHP Manager. Enable at least `mysqli`, `pdo_mysql` (if used by the host configuration), `curl`, `openssl`, `mbstring`, `json`, `fileinfo`, and `zip` as required by enabled features. Confirm that the deployed PHP runtime has the same required extensions.
6. Configure HTTPS before enabling the frontend to call the API.
7. Configure the live payment gateway credentials and webhook URL only after verifying the merchant account and callback-signature settings. Do not use sandbox keys in production.
8. Configure SMTP and verify delivery before relying on invitation, password, and notification email workflows.

## Database migration safety — required gate

Do not import the historical SQL dump included in the development workspace. It is intentionally excluded from this release. Do not run the migration runner against the production database as part of file upload.

The current migration sequence has 28 SQL files. The repository's database notes state that the corrected sequence has passed static parsing and automated tests, but has not yet been executed against a disposable MariaDB 10.11.16 schema. Before production schema changes:

- take and verify a restorable database backup;
- provision a disposable MariaDB 10.11.16 database;
- test the exact packaged migrations and schema validator against that disposable database;
- reconcile the migration ledger and actual schema on the target database;
- review every migration's impact and obtain explicit approval before running it on production.

Never automatically rerun a migration marked `running` or `failed`. Inspect the migration ledger and actual schema first, following the operator recovery guidance in `app/database/README.md`.

## Post-upload smoke tests

- `GET https://apiv.gatherly.com.ng/api/health` should return the API health response.
- An unauthenticated protected endpoint should return the expected `401` JSON response.
- Verify CORS preflight from `https://gatherly.com.ng` and the actual frontend origin in use.
- Verify login, invitation email, file uploads, payment checkout initialization, and signed webhook handling using controlled test accounts and provider test procedures before enabling real transactions.
- Confirm PHP errors are logged server-side and never displayed to API clients.

## Excluded from the release

The archive omits local `app/config/local.php`, `.env` files, the historical database dump, local test logs, test scripts, development router, temporary SQL runner, generated ZIP backups, and local PHPUnit cache/results. Keep these files out of public hosting.


## One-time Platform Owner API bootstrap

The first Platform Owner is provisioned through `POST /api/platform/initialSetup` (not a standalone PHP file in `public/`). On the cPanel deployment, configure `PLATFORM_OWNER_SETUP_KEY_SHA256` as an entry in the `$productionEnvironment` array in the host-only `app/config/local.php` file (copied from `local.php.example`). Use the 64-character lowercase SHA-256 hash of the one-time setup key, never the raw key. The `local.php` loader exports array entries through `putenv`, `$_ENV`, and `$_SERVER`, which the main config reads. Do not add a second `define()` for this constant: `app/config/config.php` defines it once from the environment value. Do not put the raw key or verifier in Git, frontend environment variables, or a public file.

The route additionally requires HTTPS, an approved frontend Origin, `APP_ENV=production`, and the approved production database name. It refuses to run if a Platform Owner or prior bootstrap audit record exists. After the first owner is created and sign-in is verified, remove the verifier entry from the host-only `local.php`; the route will then return HTTP 503 even before its database one-time guard is reached. The application does not automatically parse a `.env` file. Do not add the verifier to a tracked `.htaccess` file.


## Platform Owner Console — support and operations release

This release adds the extended platform operations endpoints and the tenant-facing support request workflow. It requires API and frontend deployment together.

1. Back up the target database and deploy the API source, including migration `033_platform_support_tickets.sql`.
2. Run the existing migration runner in the intended environment. For production, use the normal production migration procedure after backup and operator approval; do not use the integration-test switch.
3. Deploy the matching frontend build.
4. Sign in with the dedicated Platform Owner account and verify the organisation directory, billing analytics, diagnostics and support queue.
5. Create a support request from an authenticated tenant workspace and verify it appears in the platform support queue. Test an internal note and confirm it is not visible from the tenant support page.
6. Test suspension/reactivation only against a disposable test tenant. Verify that suspended tenant tokens are denied by the existing tenant authentication guard and that reactivation restores the previous active/trial status.

The local integration-test database has migration 033 applied for validation. Production and `gatherly_local` were not modified. Platform billing figures are operational estimates from the transaction database and must be reconciled with gateway settlement records.

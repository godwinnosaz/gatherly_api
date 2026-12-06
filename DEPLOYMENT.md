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

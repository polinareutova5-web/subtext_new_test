# REG.RU deployment package

This directory is the public web root for the PHP/MySQL release. Upload the **contents** of `backend/public/` to the hosting website directory (not the `backend` folder itself). The hosting document root should point to that directory.

## Layout and private files

- Public pages and API: this directory.
- PHP application code: `backend/app/` (must remain outside the public web root).
- Local configuration: `backend/config.local.php` (must remain outside the public web root; copy from `backend/config.local.example.php`).
- Database schema: `database/mysql/001_schema.sql` (do not upload to a public folder).
- Private homework storage: a separate writable directory outside the public web root, e.g. `/home/<hosting-user>/subtext-private/homework`.

The public pages are available at:
- `/` — student login
- `/teacher-login.html` — teacher login
- `/contest.html` — Winter Wish Contest

The short root HTML files route to the corresponding pages in `/student/`.

## Important

This package cannot operate until the MySQL database is created, the schema is applied, the protected PHP configuration is filled, and the allowed workbook exports are imported. Do not place `config.local.php`, SQL dumps, JSONL exports, CSV passwords, or homework files under the public directory.

Do not disable the old hosting deployment or change DNS until staging acceptance is complete. The repository does not have access to the REG.RU control panel, so no database or hosting changes have been made automatically.

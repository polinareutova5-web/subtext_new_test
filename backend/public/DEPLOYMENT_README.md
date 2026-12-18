# REG.RU deployment package

The deployable web root is `backend/public/`. The **whole `backend/` folder** must be uploaded so that the directory structure remains:

```
subtext/
  backend/
    app/                 # PHP code, NOT public
    bin/                 # CLI utilities, NOT public
    public/              # set this as the website document root
      index.html
      api/
      student/
    config.local.php     # private configuration, NOT public
  database/
    mysql/001_schema.sql # apply through phpMyAdmin; do not place under public
```

In the REG.RU control panel, set the domain's document root to `.../subtext/backend/public`. Do not set it to `backend/` itself. If the hosting plan cannot change the document root, stop before uploading; we will adapt the layout without exposing `app/`, `bin/` or the configuration.

## Public addresses

- `/` — student login
- `/teacher-login.html` — teacher login
- `/contest.html` — Winter Wish Contest
- `/lk.html` — student cabinet route

## Database setup (when staging is ready)

1. In REG.RU, create a **new empty MySQL database** and a separate database user with a strong password.
2. In phpMyAdmin, select that database and import `database/mysql/001_schema.sql`.
3. Copy `backend/config.local.example.php` to `backend/config.local.php` and enter the database host, database name, username and password in that file. Generate a private APP_KEY of at least 32 random characters. Never put the real config file under `public/` or commit it.
4. Create a writable homework directory outside `public/` and set `HOMEWORK_STORAGE_PATH` to its absolute path.
5. Enable HTTPS before testing login or the API.

Do not use the production database for the first import. Do not disable the old site or change DNS until the staging checks pass.

## What this repository cannot do automatically

The repository connection can update source code and run CI, but it cannot sign in to the REG.RU hosting panel or create a hosting database. No real database, hosting files or DNS have been changed. When the code is ready, I will give you the exact values/fields to enter in the panel; do not send passwords or private hosting credentials in chat.


## Historical contest entries

If the old contest sheet contains existing wishes, export it to a private CSV with columns `signature,wish,lesson,treeType,date,x,y`. Run the dry-run importer before applying:

`php backend/bin/import_winter_contest_csv.php /private/winter-wishes.csv`

Then, after reviewing the counts:

`php backend/bin/import_winter_contest_csv.php /private/winter-wishes.csv --apply`

This assumes the legacy form required consent for every saved entry. Do not put the CSV in the public directory.

# Hosting EITF HRMS on Bluehost shared hosting (no SSH)

For a non-developer with cPanel access. Uses PostgreSQL, PHP 8.2+, cron and AutoSSL.
On your own server or a VPS use [HOSTING-DEDICATED-SERVER.md](HOSTING-DEDICATED-SERVER.md) instead.

Replace `example.com` with your domain and `cpuser` with your cPanel username.

## 0. Prepare the files (on a developer's computer, once per release)

```bash
deploy/bluehost/build.sh --domain example.com --api-sub api --web-sub hrms --apk
# Only to carry over existing data (needs: brew install libpq); writes data.sql, no passwords inside:
PGPASSWORD=your_local_db_password dist/bluehost/database/data-export.sh
```

You get `dist/bluehost/` with: `hrms-api.zip`, `hrms-web.zip`, `database/schema.sql`,
`database/data-export.sh`, `env.production.template`, `app-release.apk`.
(`--skip-flutter` builds only the API. `data.sql` is only needed to carry over existing data.)

## 1. Create the two subdomains
1. cPanel > **Domains** (or **Subdomains**) > **Create A New Domain**.
2. Create `api.example.com` and `hrms.example.com`.
3. For `api.example.com` set **Document Root** to `hrms-api/public` (untick "share with main domain"). This folder does not exist yet; cPanel creates it and the zip fills it later.
4. For `hrms.example.com` keep the default root (e.g. `hrms.example.com`).

## 2. Check PHP
cPanel > **Select PHP Version** > choose **8.2 or newer** > tick extensions: `pdo_pgsql`, `pgsql`, `bcmath`, `mbstring`, `gd`, `intl`, `zip`, `fileinfo`, `openssl` > Save.

## 3. Create the database
1. cPanel > **PostgreSQL Databases**.
2. Create database `hrms` (it becomes `cpuser_hrms`).
3. Create user `hrmsuser` with a strong password (becomes `cpuser_hrmsuser`). Write both down.
4. **Add User To Database**: pick user and database > tick **ALL PRIVILEGES** > Make Changes.

## 4. Load the tables and data (phpPgAdmin)
1. cPanel > **phpPgAdmin** and log in with the user from step 3.
2. Click database `cpuser_hrms` > **SQL** tab > **Choose File** `schema.sql` > **Execute**. (Creates the 98 tables.)
3. Only when moving existing data: same screen, choose `data.sql` > Execute. If it is too big, split it (`split -l 20000 data.sql part_`) and run the parts in order.
4. Empty database with no data.sql? Skip 4.3; the installer (step 7) also builds the tables if they are missing.

## 5. Upload the programs (File Manager)
1. cPanel > **File Manager** > go to your **home folder** (`/home/cpuser`, not public_html).
2. **Upload** `hrms-api.zip` > right-click it > **Extract** (to `/home/cpuser`). You now have `/home/cpuser/hrms-api/`. Delete the zip afterwards.
3. Open folder `hrms.example.com` > **Upload** `hrms-web.zip` > **Extract** there. Make sure **Settings > Show Hidden Files (dotfiles)** is ticked and you can see `.htaccess` and `index.html`. Delete the zip.

## 6. Create the settings file (.env)
1. In `/home/cpuser/hrms-api/` click **+ File**, name it `.env`.
2. Open `env.production.template` in a text editor, copy everything, Edit `.env`, paste, Save.
3. Fill these (everything else can stay):
   - `INSTALL_TOKEN`: a long random word you invent (30+ letters/numbers).
   - `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`: from step 3.
   - `JWT_ACCESS_SECRET`, `JWT_REFRESH_SECRET`, `OTP_HASH_SECRET`, `INTEGRATION_SECRET_KEY`, `STORAGE_SIGNING_SECRET`: five different random 48+ character strings.
   - `SMS_*` (OTP by SMS) and/or `SMTP_*`/`MAIL_*` (OTP by email): from your SMS provider / a mailbox made in cPanel > Email Accounts.
   - Leave `APP_KEY` empty (the installer creates it). The URLs already point to your subdomains.
4. Right-click folders `storage` and `bootstrap/cache` > **Change Permissions** > `755` (use `775` if step 7 says "not writable") > tick "recurse into subdirectories".

## 7. Run the installer
1. Open `https://api.example.com/install?token=YOUR_INSTALL_TOKEN` (before AutoSSL is ready, use `http://`).
2. All rows must say **OK**. Fix any red row (see the table below), reload.
3. Click **Run install**. It creates the app key, prepares tables, caches settings and links storage, then locks itself.
4. Edit `.env` and delete the `INSTALL_TOKEN` line.
   To re-run later: delete `storage/app/installed.lock` and set INSTALL_TOKEN again.

## 8. Set the scheduled job (cron)
1. cPanel > **Cron Jobs** > **Add New Cron Job** > choose **Once Per Minute (* * * * *)**.
2. Command (one line):
   ```
   /usr/local/bin/php /home/cpuser/hrms-api/artisan schedule:run >/dev/null 2>&1
   ```
3. Find the right PHP path if needed: cPanel > **MultiPHP Manager** shows the version; typical Bluehost paths are `/usr/local/bin/php` or `/opt/cpanel/ea-php82/root/usr/bin/php`. To be sure, add a temporary cron job `which php` with your email in "Cron Email" and read the result, or ask Bluehost chat.
4. Save. This one line runs every Laravel scheduled task. Nothing else needs to run in the background.

## 9. HTTPS (AutoSSL)
cPanel > **SSL/TLS Status** > tick both subdomains > **Run AutoSSL**. Wait a few minutes until a padlock shows. The `.htaccess` files already redirect http to https.

## 10. Test checklist
- [ ] `https://api.example.com/api/v1/health` shows `"status":"ok","db":"ok"`.
- [ ] `https://hrms.example.com` shows the login page (not blank).
- [ ] Log in as admin; open Employees.
- [ ] Generate a **payslip PDF** for one employee and open it.
- [ ] Request a mobile **OTP**: the SMS (or email) arrives.
- [ ] Mark attendance with selfie and location from a phone.
- [ ] Next morning: `storage/logs/` has fresh files and no errors (proves cron runs).

## 11. Install the Android app
1. Send `app-release.apk` to the phone (WhatsApp, email, Drive).
2. Phone **Settings > Security (or Apps) > Install unknown apps** > allow for the app you opened the file from.
3. Tap the APK > **Install**. Open **EITF HRMS** and log in. (Allow camera and location when asked.)
4. Updates: install the newer APK over the old one.

## 12. Backups
- cPanel > **Backup** (or Bluehost "Site Backup" / JetBackup): keep daily/weekly full backups ON. This covers `.env` and `storage/` uploads.
- Database export weekly: cPanel > **phpPgAdmin** > select database > **Export** > Structure and data > SQL > Save. Store the file somewhere outside Bluehost. (Optional: a cron `pg_dump` is usually not available on shared hosting.)
- Keep `.env` in a password manager. Do not change `APP_KEY` later.

## Troubleshooting

| Problem | Cause / fix |
|---|---|
| 500 error on the API | Open `/home/cpuser/hrms-api/storage/logs/laravel.log` in File Manager (last lines). Usually `storage` or `bootstrap/cache` not writable (set 775), wrong DB value in `.env`, or `.env` missing. After editing `.env` delete `bootstrap/cache/config.php` so it reloads. |
| `/install` shows 404 | `INSTALL_TOKEN` missing in `.env`, or `storage/app/installed.lock` exists (already installed). |
| `/install` row "pdo_pgsql" red | Step 2: enable `pdo_pgsql` in Select PHP Version for the **api** subdomain. |
| Database connection FAILED | Name/user must include the `cpuser_` prefix; user must be added to the database with ALL PRIVILEGES; `DB_HOST=localhost`. |
| Whole API shows a directory listing or "Forbidden" | Subdomain document root is not `hrms-api/public`. Fix in cPanel > Domains. |
| Web page is blank/white | `.htaccess` was not uploaded (hidden file) or `index.html` is not in the subdomain root directly (not inside a `web` folder). Press F12 > Console: a "Content Security Policy" error means the API address in `.htaccess` differs from the real one: rebuild with the correct `--domain/--api-sub`. Clear browser cache. |
| Login fails with "CORS" / "Failed to fetch" | `CORS_ORIGINS` in `.env` must equal `https://hrms.example.com` exactly (no slash); then delete `bootstrap/cache/config.php`. |
| Old version still shows after update | Hard refresh (Ctrl+Shift+R); `index.html` is never cached, but the service worker may need one reload. |
| Cron not firing | Check the PHP path (step 8), the username in the path, and that `storage/logs` gets new lines. Add `>> /home/cpuser/cron.log 2>&1` instead of `/dev/null` to see errors. |
| OTP SMS not arriving | Template/Sender ID must match your DLT registration exactly; check `storage/logs/laravel.log`. |
| "Upload too large" in phpPgAdmin | Split `data.sql` (step 4) or raise `upload_max_filesize` in Select PHP Version > Options. |

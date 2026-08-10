# Deployment Guide

## 1. GitHub cannot run PHP — you need real PHP hosting

GitHub Pages only serves static files (HTML/CSS/JS). It cannot execute PHP.
GitHub should only be used as your **source code repository**. For the app
itself, you need actual PHP hosting:

- **Shared hosting** (cPanel-based, e.g. common Bangladeshi hosts) — cheapest,
  works fine for 2–3 users. Make sure it offers **PHP 8.1+**.
- **VPS** (DigitalOcean, Vultr, etc.) — more control, needed if you want SSH/CLI cron.
- **Managed PHP platforms** (Railway, Render) — easy deploys straight from GitHub.

Whichever you choose, you'll typically:
1. Push code to GitHub.
2. Either connect the host to your GitHub repo for auto-deploy, or `git pull` /
   upload via FTP/SFTP on the server.
3. Run `composer install` on the server (not before zipping/pushing — `vendor/`
   should never be committed).

## 2. Required PHP extensions

Check with `php -m` on your hosting:

| Extension | Used for |
|---|---|
| `curl` | Google Drive API calls |
| `json` | everything — data storage format |
| `mbstring` | Bengali/English text handling |
| `session` | login sessions |
| `zip` | encrypted backups (`modules/backup`) |
| `fileinfo` | validating uploaded CSV/images |
| `openssl` | Google OAuth (usually bundled) |

Most shared hosts have these by default. If `zip` or `fileinfo` are missing,
ask your host to enable them (cPanel → Select PHP Version → Extensions).

## 3. SSL (HTTPS) is required, not optional

- Session cookies are set `secure` automatically once HTTPS is detected — on
  plain HTTP they simply won't get the `secure` flag, which weakens security.
- **Camera barcode scanning won't work at all without HTTPS** — browsers only
  allow camera access on secure origins.
- Most hosts offer a free Let's Encrypt SSL certificate — enable it.

## 4. Google Cloud / Drive setup

1. Go to [Google Cloud Console](https://console.cloud.google.com/) → create a project.
2. Enable the **Google Drive API**.
3. Configure the **OAuth consent screen** (External, add your own Google account as a test user if it stays in "Testing" mode).
4. Create an **OAuth Client ID** (Web application).
   - Authorized redirect URI: `https://yourdomain.com/install.php`
5. Download the credentials JSON and save it as `storage/credentials.json` on
   the server (never commit this file — it's already in `.gitignore`).

## 5. Secret files (never commit these)

Create these directly on the server, not in git:

- `storage/credentials.json` — from Google Cloud (step 4).
- `storage/backup_key.txt` — a strong random passphrase, used to encrypt backups.
  Example: `openssl rand -base64 32 > storage/backup_key.txt`
- `storage/cron_secret.txt` — only needed if using the URL-triggered cron
  endpoint (`api/cron_backup.php`) instead of real CLI cron.
  Example: `openssl rand -hex 24 > storage/cron_secret.txt`

Alternatively, if your host supports environment variables, you can set
`BACKUP_ENCRYPTION_KEY` and `CRON_SECRET` instead of these files.

## 6. File permissions

```
chmod -R 755 pharmacy/
chmod -R 700 pharmacy/storage/
```

The `storage/` folder must be writable by the web server user.

## 7. Cron jobs (automatic daily/weekly/monthly backups)

**If your host gives you SSH/CLI access**, add real cron jobs:
```
0 2 * * *   php /home/youruser/pharmacy/cron/backup.php daily
0 3 * * 0   php /home/youruser/pharmacy/cron/backup.php weekly
0 4 1 * *   php /home/youruser/pharmacy/cron/backup.php monthly
```

**If your host only offers "visit a URL" cron** (common on basic shared
hosting / cPanel "Cron Jobs that curl a URL"), use the API endpoint instead:
```
0 2 * * *   curl "https://yourdomain.com/api/cron_backup.php?type=daily&token=YOUR_CRON_SECRET"
0 3 * * 0   curl "https://yourdomain.com/api/cron_backup.php?type=weekly&token=YOUR_CRON_SECRET"
0 4 1 * *   curl "https://yourdomain.com/api/cron_backup.php?type=monthly&token=YOUR_CRON_SECRET"
```
Or use a free external pinger like cron-job.org pointed at the same URLs.

## 8. First-time setup

1. Visit `https://yourdomain.com/install.php`.
2. Authenticate with Google Drive (this is separate from app login — it's
   the account whose Drive will store the pharmacy's data).
3. Create the Owner account (choose your own username/password — there is
   no default admin account).
4. Log in and start adding medicines, or use Bulk Import (CSV) to load your
   existing medicine list.

## 9. Quick smoke test checklist

- [ ] Login works, wrong password 5x triggers a lockout message
- [ ] Add a medicine with opening stock → appears in Medicine List with correct stock
- [ ] POS: search/add to cart, complete a cash sale → invoice prints
- [ ] Purchase: add a batch via Purchase module → stock increases
- [ ] Dashboard numbers update after the above (Today's Sales/Purchase)
- [ ] "Sync Now" button on dashboard returns success
- [ ] Backup & Restore → "Backup Now" creates a file; try a Restore on a test install first
- [ ] Two browser tabs logged in as different users, both adding stock to the
      same medicine at the same time — stock ends up correct (no lost updates)

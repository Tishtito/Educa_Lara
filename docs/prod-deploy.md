# Production deployment guide

How Elimu Pass production is set up on **codepasstech-uno**, and how to run it
afterwards. Do Parts 1–8 once, in order. Parts 9–11 are for every day after.

| App | Address | Folder on the server |
|---|---|---|
| Educa_Lara (API) | https://api.elimupass.co.ke | `/home/tito/Elimupass/Educa_Lara/current` |
| Educa_Admin | https://admin.elimupass.co.ke | `/home/tito/Elimupass/Educa_Admin/current` |
| Educa_Portal | https://portal.elimupass.co.ke | `/home/tito/Elimupass/Educa_Portal/current` |

- **Production:** every push to `main` deploys here.
- **Staging:** every push to `dev` deploys to the old server (codepasstech.top).
- **Server:** `13.140.177.191`, SSH alias `codepasstech-uno`, user `tito`.

Each step says who does it. **You** = a person with the sudo password and the
GitHub, Cloudflare and Mailgun accounts. **Claude or you** = needs no root and no
account sign-in. "On your computer" means in the `Codepasstech` projects folder.

> **Never commit a password, key or `.env`.** Secrets belong in three places:
> the server's `.env`, GitHub's secrets page, and your password manager.

### The server receives builds, not the code repositories

GitHub Actions tests and builds each app, then sends only the finished build:

- **Admin and Portal:** the compiled website (`dist/`).
- **API:** a package of the PHP files it runs, with their libraries. No git
  history, tests, docs or development tools, and the server has no access to
  GitHub. PHP is not compiled, so these files can still be read on the server.

```
Educa_Lara/
  shared/.env          settings, kept between releases
  shared/storage/      uploads, logs and PDFs, kept between releases
  releases/<time>/     one package each; the last five are kept
  current              points at the live release
```

Never edit files under `releases/` or `current/`: the next deploy replaces them.

### Read this first: the server is shared

**geopinproperties.co.ke is live on the same server**, on PHP 8.2. Four rules
keep it safe:

1. Plain `php` must stay 8.2. For Elimu Pass always type **`php8.4`**.
2. Never run `sudo supervisorctl restart all` or a bare `update`. Name the
   group: `sudo supervisorctl restart elimupass:*`.
3. Always run `sudo nginx -t` before `sudo systemctl reload nginx`.
4. Don't run `apt upgrade` or reboot without planning for both sites.

---

## Part 1: Commit and merge the code — you

Production is built from `main`, so this comes first. The commands
below add only the deployment files. Any other uncommitted work (such as the
timetable changes) stays out, to commit separately.

**1.1 Educa_Lara**

```bash
cd ~/Projects/Codepasstech/Educa_Lara
git switch -c feat/production-deploy
git add .env.example .github/workflows/ci.yml app/Console/Commands/CreatePlatformAdmin.php database/seeders/DatabaseSeeder.php deploy docs/deployment-vps.md docs/email.md docs/prod-deploy.md tests/Feature/ProductionSetupTest.php
git status          # check the list under "Changes to be committed"
git commit -m "Production deploy from main to elimupass.co.ke"
git push -u origin feat/production-deploy
```

**1.2 Educa_Admin.** The branch `feat/teaching-materials` also holds the
timetable, teaching materials and staff import pages, which were **not in `dev`**
when this was written. Merge this branch, or production will lack them.

```bash
cd ~/Projects/Codepasstech/Educa_Admin
git branch --show-current        # feat/teaching-materials
git add .github/workflows/ci.yml deploy/deploy.sh DEPLOY.md
git commit -m "Production deploy from main to elimupass.co.ke"
git push
```

**1.3 Educa_Portal**

```bash
cd ~/Projects/Codepasstech/Educa_Portal
git switch -c feat/production-deploy
git add .github/workflows/ci.yml deploy/deploy.sh DEPLOY.md
git commit -m "Production deploy from main to elimupass.co.ke"
git push -u origin feat/production-deploy
```

**1.4 On GitHub, in each repo:** open a pull request from the branch into `dev`,
wait for the checks, and merge. Then open one from `dev` into `main`, and merge.

**Expect:** in Educa_Lara, the `main` run's *Tests* and *Build the production
package* pass, and *Deploy to production* **fails** with "secret is not set". In
Admin and Portal the build itself fails, because `PROD_VITE_API_URL` is not set.
That is normal until Part 5.

---

## Part 2: DNS — you, in Cloudflare

DNS → Records → Add record, three times:

| Type | Name | IPv4 address | Proxy status |
|---|---|---|---|
| A | `api` | `13.140.177.191` | **DNS only** (grey) |
| A | `admin` | `13.140.177.191` | **DNS only** (grey) |
| A | `portal` | `13.140.177.191` | **DNS only** (grey) |

Grey for now: the server must get its certificate first. Part 8 turns the proxy on.

**Check, on your computer:**

```bash
dig +short api.elimupass.co.ke admin.elimupass.co.ke portal.elimupass.co.ke
```

**Expect:** `13.140.177.191` three times.

---

## Part 3: Server packages, database and web server

**3.1 Copy the setup files — Claude or you, on your computer**

```bash
cd ~/Projects/Codepasstech/Educa_Lara
ssh codepasstech-uno 'mkdir -p ~/Elimupass/setup && chmod 700 ~/Elimupass/setup'
scp -r deploy/production/* codepasstech-uno:Elimupass/setup/
```

**3.2 Run the setup script — you, on the server**

Read it first (`less ~/Elimupass/setup/setup-root.sh`), then:

```bash
sudo bash ~/Elimupass/setup/setup-root.sh
```

It pins plain `php` to 8.2, then installs PHP 8.4. It also creates a separate
`elimupass` system user, the API's folders, the PHP pool, the database, the
certificate and the three nginx sites.

- **If it asks about upgrading packages:** read the list. Updates to small shared
  PHP packages are normal. Type `yes` to go on; anything else stops it.
- **If it stops,** it says why. Fix that and run it again; finished steps are safe
  to repeat.

**Expect:** the last lines say `unchanged` for the other site, then `Done`. The
new addresses show 403, 404 or 502 for now, because nothing is deployed yet.

The generated database password is in `~/Elimupass/setup/db-password`.

---

## Part 4: Settings, on the server

No sudo in this part.

**4.1 Create the settings file — Claude or you**

```bash
cd ~/Elimupass/Educa_Lara/shared
cp ~/Elimupass/setup/env.production.example .env && chmod 640 .env
sed -i "s/^DB_PASSWORD=.*/DB_PASSWORD=$(cat ~/Elimupass/setup/db-password)/" .env
sed -i "s#^APP_KEY=.*#APP_KEY=$(php8.4 -r 'echo "base64:".base64_encode(random_bytes(32));')#" .env
```

Run this **once only**: a second run replaces the key.

**4.2 Email, alerts and the key — you**

```bash
nano ~/Elimupass/Educa_Lara/shared/.env
```

- `MAIL_PASSWORD="…"`: the password of the Mailgun SMTP user
  `no-reply@mg.elimupass.co.ke`. Keep the quotes. Setting up Mailgun:
  [email.md](email.md).
- `OPS_ALERT_EMAIL=`: where to send queue and failed-job alerts.
- `APP_KEY`: **copy it to your password manager.** Without it, encrypted data in a
  restored backup cannot be read.

---

## Part 5: Connect GitHub and deploy

**5.1 Create one key per app — Claude or you, on your computer**

```bash
for app in api admin portal; do ssh-keygen -t ed25519 -N '' -C "github-actions elimupass-$app" -f ~/.ssh/elimupass_${app}_ci; done
```

**5.2 Install the deploy scripts — Claude or you, on your computer**

```bash
cd ~/Projects/Codepasstech
ssh codepasstech-uno 'mkdir -p ~/bin'
scp Educa_Lara/deploy/production/api-release.sh codepasstech-uno:bin/elimupass-api-deploy
scp Educa_Admin/deploy/deploy.sh codepasstech-uno:bin/elimupass-admin-deploy
scp Educa_Portal/deploy/deploy.sh codepasstech-uno:bin/elimupass-portal-deploy
for app in api admin portal; do scp Educa_Lara/deploy/production/$app-deploy.conf codepasstech-uno:bin/elimupass-$app-deploy.conf; done
ssh codepasstech-uno 'chmod 755 ~/bin/elimupass-*-deploy'
```

**5.3 Allow each key to run only its own script — Claude or you**

Run **once**: it adds three lines to `~/.ssh/authorized_keys` on the server.

```bash
for app in api admin portal; do echo "restrict,command=\"/home/tito/bin/elimupass-$app-deploy\" $(cat ~/.ssh/elimupass_${app}_ci.pub)"; done | ssh codepasstech-uno 'cat >> ~/.ssh/authorized_keys'
```

`restrict` means no shell and no tunnels: each key can only deliver a release of
its one app. **The API key still deserves care:** what it delivers is code that
runs on the server as `tito`, so whoever holds it, or can push to `main`, controls
production. Protect `main` in GitHub (Settings → Branches): require a pull request
and passing checks.

**Check that your own sign-in still works in a second terminal
before closing the first.**

**5.4 Get the server's identity line — on your computer**

```bash
ssh-keyscan -t ed25519 13.140.177.191 2>/dev/null | tee /tmp/uno_known_host | ssh-keygen -lf -
cat /tmp/uno_known_host
```

**Expect** this fingerprint:
`SHA256:C92Bv8t3jAmzu1A0dXfL/+T1EhYx10leJmy5tT+CPi8`.

**5.5 Add the secrets — you, on GitHub**

In **each** repo: Settings → Secrets and variables → Actions → **Secrets**.

| Secret | Value |
|---|---|
| `PROD_DEPLOY_SSH_KEY` | The whole **private** key file, including the BEGIN and END lines (table below) |
| `PROD_DEPLOY_HOST` | `13.140.177.191` (not a domain: Cloudflare does not carry SSH) |
| `PROD_DEPLOY_USER` | `tito` |
| `PROD_DEPLOY_KNOWN_HOSTS` | The line from 5.4 that starts with `13.140.177.191 ssh-ed25519` |

| Repo | Private key file |
|---|---|
| Educa_Lara | `~/.ssh/elimupass_api_ci` |
| Educa-Admin | `~/.ssh/elimupass_admin_ci` |
| Educa-Portal | `~/.ssh/elimupass_portal_ci` |

In **Educa-Admin and Educa-Portal** only, on the **Variables** tab:

| Variable | Value |
|---|---|
| `PROD_VITE_API_URL` | `https://api.elimupass.co.ke/api` |

Leave the existing secrets and variables without `PROD_` alone: staging uses them.

**5.6 Run the first deploys — you, on GitHub**

Actions → the latest run on `main` → **Re-run all jobs**. Do Educa_Lara first, and
once it is green, Educa-Admin and Educa-Portal.

The first API release creates the tables and adds only levels, grades, roles and
the grading scale: no accounts and no schools.

**Expect:** the API log ends with `Installed … Next: start the workers`. The other
two end with `Deployed … -> 200`. `https://api.elimupass.co.ke/up` says 500 until
Part 6.

Do Part 6 before the next API deploy: later deploys refuse to run without workers.

---

## Part 6: Start the workers — you, on the server

```bash
sudo bash ~/Elimupass/setup/setup-root.sh --workers
```

It sets file permissions, starts three queue workers and the scheduler, then
waits for them to report in. This can take up to 7 minutes.

**Expect:** three `RUNNING` lines, `https://api.elimupass.co.ke/up -> 200`,
`unchanged` for the other site, and `Done`.

**Then send yourself a test email:**

```bash
cd ~/Elimupass/Educa_Lara/current && php8.4 artisan mail:test you@example.com
```

**Expect:** "Sent to…", and the message in your inbox.

---

## Part 7: Create your superadmin — you, on the server

```bash
cd ~/Elimupass/Educa_Lara/current && php8.4 artisan platform:create-admin
```

It asks for a name, username, email and a password of at least 12 characters. The
password does not show as you type.

---

## Part 8: Turn on Cloudflare's proxy — you

Only after all three deploys are green.

1. **SSL/TLS → Overview:** set the mode to **Full (strict)**. Do this first. With
   *Flexible*, the sites fall into an endless redirect.
2. **DNS → Records:** switch `api`, `admin` and `portal` to **Proxied** (orange).
   Leave every Mailgun record on DNS only.
3. **Caching → Configuration → Browser Cache TTL:** choose **Respect Existing
   Headers**, so people are not kept on an old version of the apps.

### Final checks

On your computer:

```bash
for u in api.elimupass.co.ke/up admin.elimupass.co.ke portal.elimupass.co.ke admin.elimupass.co.ke/platform geopinproperties.co.ke; do echo "$(curl -s -o /dev/null -w '%{http_code}' https://$u)  $u"; done
```

**Expect:** `200` on every line.

On the server:

```bash
php -v | head -1                                   # still 8.2
sudo supervisorctl status                          # all RUNNING, landverify too
sudo tail -3 /var/log/nginx/elimupass-api.access.log   # your own IP, not Cloudflare's
```

In the browser:

- [ ] Sign in to the admin app as superadmin.
- [ ] Create a school and invite its first administrator at an address you can read.
- [ ] The email arrives, and its link opens on `admin.elimupass.co.ke`.
- [ ] As that administrator, upload a logo.
- [ ] Sign in to the portal as a teacher, save a mark, and see the mark list update.

### Before real schools join

- [ ] **Backups off this server.** Deploys back up the database, but only when you
  deploy, and only to the same disk. Set up a daily copy somewhere else, including
  `shared/storage/app` (uploaded files) and `shared/.env`.
- [ ] **Uptime monitor** on `https://api.elimupass.co.ke/up`, expecting 200. It is
  the only alert that still works when the scheduler itself has died.
- [ ] **Revoke the old Gmail app password** that was once committed in
  `.env.example`. It is still in the git history.
- [ ] **Google sign-in** (optional): add the new addresses in Google Cloud Console.
  Set `GOOGLE_*` in `.env`, and `PROD_VITE_GOOGLE_WEB_CLIENT_ID` in both
  frontend repos.
- [ ] **M-Pesa** (optional): live keys in `.env`. See [billing.md](billing.md).
- [ ] **Mobile apps:** builds must be made with the new API address.

---

## Part 9: Everyday deploys

1. Merge work into `dev` and try it on staging.
2. Open a pull request from `dev` to `main`, and merge it.
3. Watch the run under Actions.

When a change needs both, deploy the **API first**, then the apps.

Each API deploy unpacks the new package beside the old one, backs up the database,
migrates, switches over, restarts the workers and checks `/up`. If anything fails
before the switch, the old version simply stays live. If the check fails after it,
the previous version comes back by itself, in all three apps. **Database
migrations are never undone automatically**; see Part 10.

The exact package of each deploy can be downloaded for 14 days from its run page
on GitHub, under *Artifacts*.

**After changing `shared/.env` on the server,** always run:

```bash
cd ~/Elimupass/Educa_Lara/current && php8.4 artisan config:cache && php8.4 artisan queue:restart
```

**Some files are copies, and a deploy does not update them:**

| When this changes | Do this again |
|---|---|
| `deploy/production/api-release.sh`, `deploy/deploy.sh` in Admin or Portal, or a `*-deploy.conf` | 5.2 |
| `deploy/production/supervisor.conf` or `scheduler.cron` | 3.1, then Part 6 — **before** deploying |
| `deploy/production/nginx/*` or `php-fpm-pool.conf` | 3.1, then 3.2 |

---

## Part 10: Going back

**Admin or Portal** (instant; the last three releases are kept). On the server:

```bash
ls -1 ~/Elimupass/Educa_Admin/releases
ln -sfn ~/Elimupass/Educa_Admin/releases/PREVIOUS ~/Elimupass/Educa_Admin/current
```

Then revert the bad change on `main`, or the next deploy brings it back.

**API** (instant; the last five releases are kept). On the server:

```bash
cd ~/Elimupass/Educa_Lara
readlink current; ls -1 releases; ls releases/*/FAILED
ln -sfn ~/Elimupass/Educa_Lara/releases/PREVIOUS current
cd ~/Elimupass/Educa_Lara/current && php8.4 artisan config:cache && php8.4 artisan queue:restart
```

Don't choose a release that has a `FAILED` file. The database keeps its newer
tables, which older code normally ignores. Then undo the change on `main` too, or
the next deploy brings it back (on your computer, then open a pull request):

```bash
git switch main && git pull && git switch -c revert-release
git revert COMMIT          # for a merge commit: git revert -m 1 COMMIT
git push -u origin revert-release
```

**Database:** only if a migration damaged data. This **loses everything saved
since the backup**, so be sure. Take a fresh copy first. On the server:

```bash
cd ~/Elimupass/Educa_Lara/current && php8.4 artisan down
ls -1t ~/elimupass-backups
mysqldump --single-transaction -u elimupass -p"$(cat ~/Elimupass/setup/db-password)" elimupass | gzip > ~/elimupass-backups/before-restore.sql.gz
gunzip -c ~/elimupass-backups/FILE.sql.gz | mysql -u elimupass -p"$(cat ~/Elimupass/setup/db-password)" elimupass
php8.4 artisan queue:restart && php8.4 artisan up
```

The restored tables must match the running code, so before `artisan up`, also put
`current` back to the release that was live when the backup was made.

---

## Part 11: Troubleshooting

**Where to look**

| What | Where |
|---|---|
| API errors | `~/Elimupass/Educa_Lara/shared/storage/logs/laravel-DATE.log` |
| Workers | `worker-results.log` and `worker-general.log` in the same folder |
| nginx | `/var/log/nginx/elimupass-*.error.log` |
| Queue health | `php8.4 artisan ops:check-queue`, in `current/` |
| Which version is live | `cat ~/Elimupass/Educa_Lara/current/RELEASE` (the commit) |
| A failed deploy | GitHub → Actions → the run |

| Problem | Cause and fix |
|---|---|
| `/up` returns 500 | A worker or the scheduler has stopped. `sudo supervisorctl status 'elimupass:*'`, then the worker logs. More in [deployment-vps.md](deployment-vps.md) |
| `/up` returns 502 | PHP is not running: `sudo systemctl status php8.4-fpm` |
| Deploy says `PROD_… is not set` | That secret or variable is missing in **that** repo (5.5) |
| Deploy: `Permission denied (publickey)` | The private key on GitHub does not match `authorized_keys` (5.3, 5.5) |
| Deploy: `Host key verification failed` | `PROD_DEPLOY_KNOWN_HOSTS` is wrong (5.4) |
| Deploy stops at "Workers match this release" | Part 6 was not done yet, or the worker settings changed. Do 3.1 and Part 6, then re-run |
| Deploy: ".env does not exist" or "APP_KEY is empty" | Part 4 is not finished |
| Deploy: "another release is being installed" | Wait for the other run to finish, then re-run |
| "Your PHP version … does not satisfy" | A command used `php`. Use `php8.4` |
| App opens but nothing loads, CORS error in the browser | `CORS_ALLOWED_ORIGINS` in `.env` is wrong, or `config:cache` was not run |
| "Too many redirects" | Cloudflare SSL mode is not **Full (strict)** |
| Cloudflare error 521, 525 or 526 | nginx is down, or the certificate is bad: `sudo nginx -t`, `sudo certbot certificates` |
| Certificate step fails | DNS is not pointing here yet, or is already proxied. Set it to DNS only and run 3.2 again |
| Permission errors in `shared/storage/` | Run Part 6 again; it resets permissions |
| Emails never arrive | `php8.4 artisan mail:test you@example.com` shows the reason. If that works, the workers have old settings: `php8.4 artisan queue:restart` |
| The other site breaks | `php -v` must say 8.2. If not: `sudo update-alternatives --set php /usr/bin/php8.2`, then `sudo supervisorctl restart landverify-worker:* landverify-auth-worker:*` |

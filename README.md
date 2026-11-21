# Golf Scores

Track golf rounds for a group: hole-by-hole scoring (also offline on a phone), scorecards,
an unofficial handicap index, statistics and CSV/JSON export.

PHP + Apache + SQLite in one Docker container. Data lives in a Docker volume, so updating
the container never loses it.

## Install

You need Docker with the Compose plugin. Nothing is built on the server; the image is downloaded.

```sh
mkdir ~/golfscores && cd ~/golfscores
wget https://raw.githubusercontent.com/nickbeaus/golfscores/main/compose.yaml
wget -O .env https://raw.githubusercontent.com/nickbeaus/golfscores/main/.env.example
chmod 600 .env
nano .env
docker compose up -d
docker compose logs web
```

The log shows a **setup code** and the address of the setup page. Open it, enter the code,
and create the admin account.

### Bringing over scores from the old Golf Tracker

In the old app, open **Export → Full backup** and download the JSON file. On the setup page,
choose that file under **Import existing scores**. Players, courses, holes, rounds and scores
are copied in with their original ids. If anything in the file is wrong, nothing is saved
(not even the admin account) and the page says which row is the problem.

If setup is already done, the same import works from the command line, but only into a
database that has no golf data yet:

```sh
docker compose cp golf-tracker-backup.json web:/tmp/backup.json
docker compose exec web php bin/import.php /tmp/backup.json
```

## Settings (.env)

| Setting | Meaning |
| --- | --- |
| `HOST_PORT` | Port on the Docker host that serves the site (default 8080) |
| `BASE_URL` | Public address of the site, ending with `/`. Shown in the setup message |
| `APP_TIMEZONE` | Timezone for dates, e.g. `America/Chicago` |
| `TRUSTED_PROXIES` | IP address(es) of your reverse proxy, comma-separated. Leave empty if none |

Apply changes with `docker compose up -d`.

**Behind a reverse proxy**, set `TRUSTED_PROXIES` to the proxy's IP as the container sees it.
Then login cookies are marked secure and lockouts count the real visitor's IP instead of the proxy's.
Offline scoring (the service worker) only works over HTTPS.

## Accounts

Everyone with an account sees and edits the same players, courses and rounds.

- **Members** can do everything with golf data.
- **Admins** can also add accounts, set passwords and change roles, on the **Users** page.

Anyone can change their own password under their name in the menu. Logins last 30 days without use,
so phones stay signed in between rounds. Changing a password signs that account out everywhere else.
Five wrong passwords in 15 minutes lock out that username and IP for 15 minutes.

If you're locked out or lost the admin password, use the command line:

```sh
docker compose exec web php bin/user.php list
docker compose exec web php bin/user.php reset-password <username>
docker compose exec web php bin/user.php create <username> admin
docker compose exec web php bin/user.php role <username> admin|member
docker compose exec web php bin/user.php unlock
```

## Offline scoring

**Offline Rounds** keeps a round on the phone so you can keep scoring with no signal. Open the
round once while you have signal, before you tee off. Scores are saved on the phone after every
hole and uploaded automatically when there's signal again.

If the phone's login has expired by then, the scores stay on the phone and the page shows a
**log in** link. After logging in you return to the round and the scores upload.

## Updating

Change the version in `compose.yaml`, then:

```sh
docker compose pull && docker compose up -d
```

Database changes are applied automatically at startup. Before changing an existing database,
a copy is saved in the data volume as `golf.sqlite.before-vN.<date>.bak`.

## Backups

**Export → Full backup** downloads every player, course, round and score as one JSON file
(accounts are not included). It can be imported into a fresh install as described above.

To copy the whole database file, including accounts:

```sh
docker compose exec web php -r '(new PDO("sqlite:/data/golf.sqlite"))->exec("VACUUM INTO \"/data/golf-copy.sqlite\"");'
docker compose cp web:/data/golf-copy.sqlite ./golf-$(date +%F).sqlite
docker compose exec web rm /data/golf-copy.sqlite
```

## Development

Build from this folder instead of downloading the image:

```sh
cp .env.example .env
docker compose -f compose.yaml -f compose.build.yaml up -d --build
```

| Path | Contents |
| --- | --- |
| `app/html/` | The pages (Apache's web root) |
| `app/includes/` | Settings, database, accounts, handicap math, import (not reachable from the web) |
| `app/migrations/` | Database schema, applied in order at startup |
| `app/bin/` | Command-line tools: `migrate.php`, `user.php`, `import.php` |
| `docker/` | Apache, PHP and startup configuration |

## Releasing

Pushing a version tag builds the image for amd64 and arm64 and publishes it to
`ghcr.io/nickbeaus/golfscores`:

```sh
git tag v1.0.1
git push && git push origin v1.0.1
```

Set the same version in `compose.yaml` and commit it before tagging.

# Deploying VAAK

Production deploys run from GitHub Actions. The workflow is [`.github/workflows/deploy-production.yml`](../.github/workflows/deploy-production.yml). It is manual (`workflow_dispatch` on `main`). It deploys a commit that is already on `main` and has a green CI check, or a version-only release commit whose parent has that check. The activate job waits on the GitHub Environment named `production` and runs on a self-hosted runner on the production host. GitHub-hosted runners cannot SSH to the server, so this workflow does not use SSH.

Nothing in this workflow publishes the Jekyll blog. `NovaLandia/update_site.sh` stays the blog publisher. It `rsync -avz --delete`s the site root. That script is not in this repository. It must never delete `api/` or `vaak/`. The exclude has to be `--exclude '/api'` and `--exclude '/vaak'` on every rsync that uses `--delete`, with no trailing slash: `--exclude '/api/'` matches a directory only, so a symlink at that path is not excluded and `--delete` can remove it. Do not pass `--delete-excluded`. This deploy never writes the site root, `clearance/`, `/img/profile`, or `update_site.sh`.

`/srv/mkultra/html/api` and `/srv/mkultra/html/vaak` stay **real directories**. Activation rsyncs into those directories only, refuses any other destination, and checks that both directories still exist afterwards. rsync of `release/api/` into `html/api/` deletes files inside the directory. It does not remove the directory.

The production host is the documented machine (bots, Bluesky feeds, the Jekyll site, and VAAK). Web roots are `/srv/mkultra/html/api` and `/srv/mkultra/html/vaak`. The worker path is `/usr/local/bin/vaak-worker`. The app env file is `/etc/mkultra/vaak.env`. PHP-FPM is `php8.3-fpm.service`. The host is Ubuntu 24.04.4 LTS, x86_64, glibc 2.39. The workflow still builds the binary inside `debian:bookworm-slim` (glibc 2.36), which that host can run.

## Versions and releases

`api/ap-version.php` is the only version source. It holds `VAAK_CHANNEL`, `VAAK_VERSION`, and `VAAK_VERSION_DATE`.

The login and registration page is `vaak/index.php` (`/vaak/` and `/vaak/?mode=register`). Both modes render `vaak_version_label()` from that file. The signed-in shell in `api/ap-admin.php` does the same. Do not hardcode a version on those pages.

Versions follow [SemVer](https://semver.org): `MAJOR.MINOR.PATCH`, no leading zeros. Every production deploy is a release. The `version_bump` input picks the step:

| `version_bump` | 0.10.3 becomes | When |
| --- | --- | --- |
| `auto` (default) | 0.11.0 or 0.10.4 | minor if a merged PR is labeled `enhancement` or `breaking`, otherwise patch |
| `patch` | 0.10.4 | force a patch release |
| `minor` | 0.11.0 | force a minor release |
| `major` | 1.0.0 | only ever by hand |
| `none` | 0.10.3 | ship the version already in the tree, no new commit |

Releases up to 0.9.83 used a two-digit counter (0.9.05). Those numbers still parse, so old commits and rollbacks keep working, but new numbers never have leading zeros. `deploy/bump_version.py` is the implementation and `deploy/test_bump_version.py` locks it.

### Release notes

Notes come from GitHub's generated release notes: the PRs merged since the previous tag, grouped by label using `.github/release.yml` (Breaking changes, Security, Features, Fixes, Performance, Maintenance, Other). `.github/workflows/pr-labels.yml` labels PRs by path and guesses a type label from the title when a PR opens without one; fix the label by hand when the guess is wrong, and add `skip-changelog` to leave a PR out. `auto` reads the same groups (`deploy/release_notes.py`).

The bump writes:

- `api/ap-version.php`
- the current-release, notes, and status lines in `README.md`
- the deployed-release line in `rust/README.md`
- a new section at the top of `CHANGELOG.md` holding those notes (older sections are never rewritten)

GitHub does not run CI on a commit this workflow pushes with its own token. The deploy does not wait for checks on that commit. The guard job has already required a green check on the parent. Before activation, the new commit must have that parent, a version that is one patch, minor, or major step ahead, and a diff that only touches the files above. `deploy/release_commit.py` checks the file list and that the bytes match what `deploy/bump_version.py` would write with the notes in the new `CHANGELOG.md` section (so the CHANGELOG can only gain that one section).

If `main` is already that release commit, or later commits did not change the app, a bumping run does not take the next number while the server's live version is still lower. It ships the version already in the tree. The live number is read from `/srv/mkultra/html/api/ap-version.php` on the production host. An equal or newer server stops the run instead of inventing the next number. `version_bump=none` still deploys the commit you named, including a redeploy of the version that is already live.

After a successful activate, the workflow pushes an annotated tag `v<version>` and opens a GitHub Release whose notes are that version's `CHANGELOG.md` section (or GitHub's generated notes when the tree has no section, e.g. a `none` redeploy of an old release). The tag is created only after the health check passes. If a later step fails after the version commit is already on `main`, run the workflow again with `sha` empty and `version_bump=auto`: the release commit is reused, not bumped again.

NodeInfo `software.version` stays `1.0.0`, and the Mastodon instance `version` stays `4.5.0 (compatible; vaak)`. Those strings are client-compatibility markers, not this counter.

## What you run

1. Create the GitHub Environment `production` and add yourself as a required reviewer. The workflow cannot create that protection; it only selects the environment name. This workflow does not read deploy secrets. Do not put an SSH private key on the environment.
2. Install the self-hosted runner (below) with labels `self-hosted` and `vaak-prod`, running as `vaak-deploy`, registered on this repository only.
3. Actions → Deploy production → Run workflow, from `main`.
   - `action=deploy`
   - `sha` empty for the current tip of `main`. A full SHA has to be that same tip.
   - `version_bump=auto` (default), or `patch`, `minor`, `major`, `none` (see the table above)
4. The guard job checks CI on the source commit. The build job compiles `vaak-worker` from that CI-green commit and uploads the binary. Approve the `production` environment prompt. The self-hosted job then either publishes a version commit (parent already green, diff limited to the version files, no CI wait) or, when that version is already on `main` and the server is still older, ships it as-is. It then activates the release locally.
5. The guard job's summary shows the commit and the version it intends to ship. CI must report at least one successful check on the source commit other than the jobs in this workflow. A pending or failed check blocks the deploy. A normal commit with no other checks is refused. A version-only release commit is accepted when its parent has that green CI.

`main` has to allow `github-actions[bot]` to push the version commit and the tag. If branch protection blocks that, add a bypass for the bot or the deploy stops before it activates.

There is no SSH step. Delete the secret `VAAK_DEPLOY` if it is still present: that was a personal SSH key, and a personal key must not be a deploy credential. Delete `VAAK_SSH_HOST`, `VAAK_SSH_USER`, `VAAK_SSH_KEY`, and `VAAK_SSH_KNOWN_HOSTS` too if they were added. This workflow does not read them.

## Self-hosted runner

GitHub-hosted runners cannot reach SSH on this host. The activate and rollback jobs run on the server as `vaak-deploy`.

Register a **repository** runner on `cmdr-nova/VAAK`, not an organization runner. In the runner's `config.sh`, add the label `vaak-prod` (`self-hosted` is added automatically). Install the service as `vaak-deploy`, not as root:

```bash
install -d -o vaak-deploy -g vaak-deploy /home/vaak-deploy/actions-runner
# As vaak-deploy, from the unpacked runner directory:
./config.sh --url https://github.com/cmdr-nova/VAAK --token '<one-time token from repo Settings → Actions → Runners>' --name vaak-prod --labels vaak-prod --unattended
./svc.sh install vaak-deploy
./svc.sh start
```

`svc.sh install` writes a systemd unit that runs `run.sh` as `vaak-deploy`. Leave it that way. Do not point the unit at root. The activate step uses `python3` from the stdlib (no extra packages), plus `bash`, `rsync`, `tar`, and the system `php`. Ubuntu 24.04 has those. The GitHub Release is tagged from a GitHub-hosted job after activate succeeds, so the server does not need the `gh` CLI.

This repository is public. A self-hosted runner will execute whatever workflow job names its labels. A pull request from a fork can propose a workflow that uses `runs-on: [self-hosted, vaak-prod]` and omit the `production` environment, and GitHub will not ask the environment reviewers. The runner must not pick up those jobs.

- The deploy workflow is `workflow_dispatch` only, and its self-hosted jobs also require `github.repository == cmdr-nova/VAAK`, `github.ref == refs/heads/main`, and the `production` environment.
- Do not put the `vaak-prod` label on any other workflow, including pull-request CI.
- In Settings → Actions → General, require approval for all outside collaborators, and do not approve a fork workflow that targets this runner.
- Do not send repository secrets to workflows from fork pull requests (the GitHub default).

The runner only needs outbound HTTPS to GitHub. It does not open an SSH port.

## One-time server setup

Do this as root on the host. Do not point the release tree at the Jekyll document root, and do not replace `html/api` or `html/vaak` with symlinks.

```bash
id vaak-deploy >/dev/null 2>&1 || useradd --system --create-home --shell /bin/bash vaak-deploy
install -d -o vaak-deploy -g www-data -m 2775 /srv/mkultra/vaak-releases/{releases,incoming,bin}
usermod -aG www-data vaak-deploy

# api and vaak stay real directories. Group-writable and setgid so vaak-deploy
# can replace files and www-data can read what the deploy writes.
chgrp www-data /srv/mkultra/html/api /srv/mkultra/html/vaak
chmod 2775 /srv/mkultra/html/api /srv/mkultra/html/vaak
find /srv/mkultra/html/api /srv/mkultra/html/vaak -type d -exec chmod 2775 {} +
find /srv/mkultra/html/api /srv/mkultra/html/vaak -type d -exec chgrp www-data {} +

# Seed a rollback target from the tree that is already live.
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
REL="/srv/mkultra/vaak-releases/releases/legacy-${STAMP}"
install -d -o vaak-deploy -g www-data -m 2775 "$REL"
cp -a /srv/mkultra/html/api "$REL/api"
cp -a /srv/mkultra/html/vaak "$REL/vaak"
install -d -o vaak-deploy -g www-data -m 2775 "$REL/bin"
install -m 0755 /usr/local/bin/vaak-worker "$REL/bin/vaak-worker"
php -r 'require $argv[1]; echo VAAK_VERSION, "\n";' /srv/mkultra/html/api/ap-version.php > "$REL/VERSION"
printf 'legacy\n' > "$REL/REVISION"
chgrp -R www-data "$REL"
printf 'legacy-%s\n' "$STAMP" > /srv/mkultra/vaak-releases/live-revision
install -m 0755 /usr/local/bin/vaak-worker /srv/mkultra/vaak-releases/bin/vaak-worker
ln -sfn /srv/mkultra/vaak-releases/bin/vaak-worker /usr/local/bin/vaak-worker
```

`/usr/local/bin/vaak-worker` is outside the blog tree. A symlink there is safe. The activate script refuses to run if `html/api` or `html/vaak` is a symlink. If an earlier experiment already replaced them with symlinks, put real directories back (`cp -aL` into a new directory, then `mv` it into place) before the next blog publish.

Leave these four files in `/srv/mkultra/html/api` alone. They are not in git. `update_site.sh` no longer copies `network-status.php` or `discord-presence.php`; the copies on the server are canonical:

- `network-status.php`
- `discord-presence.php`
- `.gts-config.php`
- `sl_visitors.json`

The activate script excludes those four names from every rsync into `html/api`, including a rollback. They are not deleted and they are not replaced from a release tree. Any other file under `api/` or `vaak/` that is not in the release is removed. Add a name to `PRESERVE_API_FILES` in `deploy/remote/vaak-release-activate.sh` before relying on another untracked file surviving a deploy.

Install the sudoers snippet after `visudo -cf`:

```bash
install -m 0440 -o root -g root deploy/vaak-deploy.sudoers /etc/sudoers.d/vaak-deploy
```

The lines grant `systemctl restart` for the VAAK units and `php8.3-fpm.service`, plus one line that runs `api/bin/deploy-canary.php` as `www-data` with no arguments. There is no `ALL`, no shell, and no `daemon-reload`. Restarting `php8.3-fpm` is a brief outage and is the intended signal so PHP-FPM loads the new files.

Create the migration env as a DDL role that is not `www-data`. The deploy runs `deploy/remote/migrate.php` as `vaak-deploy` before switching the live tree:

```bash
install -m 0640 -o root -g vaak-deploy /dev/null /etc/mkultra/vaak-migrate.env
```

```
AP_DB_DSN=pgsql:dbname=novalandia
AP_DB_USER=vaak_migrate
```

`vaak_migrate` needs `CREATE` on the application schema and must not be a superuser. The script takes a Postgres advisory lock, refuses to run when `CREATE` is missing, and fails the deploy if `ap-db.php` logs that a change was not provisioned. DDL is not wrapped in a down-migration. A failed health check puts the previous code back, but it does not undo columns that already committed.

VAAK's PHP calls `ap_db_migrate_postgres()` on normal requests, so that DDL runs as `www-data`. The function catches a missing `CREATE` and logs it. Altering a table or sequence owned by `vaak_migrate` is different: `www-data` has to be a member of `vaak_migrate`, or those requests fail and the app returns 503s. Create `vaak_migrate` as a non-superuser `LOGIN` role, transfer table and sequence ownership to it, grant `www-data` DML and default privileges, then grant the membership:

```sql
CREATE ROLE vaak_migrate WITH LOGIN NOSUPERUSER;
GRANT CREATE ON SCHEMA public TO vaak_migrate;

-- Moves tables and sequences in the application schema.
DO $$
DECLARE
  obj record;
BEGIN
  FOR obj IN
    SELECT n.nspname AS schema_name, c.relname AS object_name, c.relkind
    FROM pg_class c
    JOIN pg_namespace n ON n.oid = c.relnamespace
    WHERE n.nspname = 'public'
      AND c.relkind IN ('r', 'p', 'S')
  LOOP
    IF obj.relkind = 'S' THEN
      EXECUTE format('ALTER SEQUENCE %I.%I OWNER TO vaak_migrate', obj.schema_name, obj.object_name);
    ELSE
      EXECUTE format('ALTER TABLE %I.%I OWNER TO vaak_migrate', obj.schema_name, obj.object_name);
    END IF;
  END LOOP;
END
$$;

GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO "www-data";
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO "www-data";
ALTER DEFAULT PRIVILEGES FOR ROLE vaak_migrate IN SCHEMA public
  GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO "www-data";
ALTER DEFAULT PRIVILEGES FOR ROLE vaak_migrate IN SCHEMA public
  GRANT USAGE, SELECT ON SEQUENCES TO "www-data";

GRANT vaak_migrate TO "www-data";
```

Run that SQL as a superuser. The env file also sets `AP_DB_PASSWORD`. Keep that value only on the server. `GRANT vaak_migrate TO "www-data";` is required once tables are owned by `vaak_migrate`. `"www-data"` inherits that membership, which is what lets request-time DDL succeed.

### CPU priority tiers

`deploy/vaak-cpu-tiers.sh` gives the background units lower `CPUWeight`/`IOWeight` (and `Nice` for warmers) so page loads win when the box is busy. php-fpm, Caddy, Postgres, Redis and the Axum server keep the defaults. The release does not ship `deploy/`, so copy the script over and run it as root:

```bash
bash vaak-cpu-tiers.sh status   # what is live now
bash vaak-cpu-tiers.sh apply    # writes <unit>.d/50-vaak-cpu-tier.conf, daemon-reload
bash vaak-cpu-tiers.sh remove   # deletes only those drop-ins
```

Weights apply on reload. `Nice` applies on the next start; `apply` prints the restarts for the long-running warmers.

### Notification nudge stream

With `VAAK_NOTIF_STREAM=1` in the PHP-FPM env, each signed-in page gets a 12-hour token (Redis `vaak:notif_stream:token:v1:<sha256>`) and opens `GET /vaak/notif-stream` on the Axum server. The stream sends `event: notif` only when the owner's newest notification row, read marker, unread DMs or pending Phyrian requests change. The page then runs its usual `?ajax=notif_unread` poll, and otherwise polls every 120 s instead of every 12 s. It carries no notification content. Caps: 8 streams per owner, 400 in total, 10-minute lifetime (the browser reconnects).

Caddy has to send that one path to the worker without buffering. Put this inside the mkultra.monster site block, before the `/vaak` PHP handling:

```caddy
handle /vaak/notif-stream {
    reverse_proxy 127.0.0.1:8787 {
        flush_interval -1
    }
}
```

Order: deploy, add the Caddy block and `systemctl reload caddy`, check `curl -si 'https://mkultra.monster/vaak/notif-stream?t=x'` answers `401`, then set the flag and reload php8.3-fpm. To turn it off, remove the flag and reload php8.3-fpm; open pages fall back to polling when their stream closes.

## What the activate step does

`deploy/remote/vaak-release-activate.sh` runs on the server as `vaak-deploy`.

1. Takes a non-blocking lock at `/srv/mkultra/vaak-releases/.deploy.lock`.
2. Refuses to continue unless `html/api` and `html/vaak` are real directories, `/usr/local/bin/vaak-worker` is a symlink to `/srv/mkultra/vaak-releases/bin/vaak-worker`, and the release root is outside `/srv/mkultra/html`.
3. Extracts the tarball under `releases/<git sha>/`. The tarball is the CI artifact: filtered `api/`, `vaak/`, `bin/vaak-worker`, and `migrate.php`. `api/bin/` ships operational CLIs only: `*-backfill.php`, `*-cleanup.php`, `*-warm.php`, plus `deploy-canary.php`, `notif-projection-fill.php`, `phyrian-decay.php`, `phyrian-sync.php`, and `ranked-warm.php`. Names containing smoke, test, reference, capture, review, parity, independent, fixture, or regression stay out. `api/fixtures/` and `docs/` are omitted.
4. Runs `php -l` on the new PHP, then `migrate.php` against that tree, before copying it into the live directories.
5. `rsync -a --checksum --delete-delay --delay-updates` copies `api/` and `vaak/` into the real directories. `--checksum` replaces a file whose bytes changed even when the size and mtime match. The four canonical files above are excluded, so a deploy and a rollback both leave them as they are on disk. The worker binary is installed with `mv` onto `/srv/mkultra/vaak-releases/bin/vaak-worker`.
6. Restarts the required units, then requires `http://127.0.0.1:8787/healthz` to contain `"ok":true`, every required unit to be active, and the live `VAAK_VERSION` to match the release `VERSION` file.
   It then runs the post-deploy canary (below).
7. On a failed health check, rsyncs the previous release back the same way (still excluding the four canonical files), restarts, and exits non-zero.
8. Keeps the live release, the previous release, and five other directories. It does not touch backup timers or `/var/backups`.

Required restarts, including the brief `php8.3-fpm` restart:

- `php8.3-fpm.service`
- `vaak-redis-queue-worker.service`
- `vaak-worker-notif.service`
- `vaak-worker-notif-list.service`
- `vaak-worker-ranked-warm.service`
- `vaak-worker-thin-warm.service`
- `vaak-worker-actor-warm.service`
- `vaak-worker-ap-actor-warm.service`
- `vaak-worker-timeline-fanout.service`
- `vaak-worker-shadow-http.service` (Axum on `127.0.0.1:8787`)

Restarted only when that unit is installed **and** the diff says so:

- `vaak-worker-shadow.service`, when the diff touches `rust/vaak-worker/`, `rust/vaak-types/`, `rust/Cargo.toml`, `rust/Cargo.lock`, or `deploy/vaak-worker-shadow.service`. The workflow passes that decision from `git diff` so a fresh bookworm build of unchanged Rust does not restart it. A PHP-only deploy leaves the running shadow process on its current binary.
- `ap-bsky-jetstream@0.service` and `ap-bsky-jetstream@1.service`, when the diff touches `deploy/ap-bsky-jetstream.py`, its requirements or friend-host file, or the Jetstream unit files.

Production runs those two template instances. There is no `ap-bsky-jetstream.service`. Their `ExecStart` reads `api/deploy/ap-bsky-jetstream.py` through the real `html/api` directory, so a Jetstream diff restarts both installed instances. Oneshot timers pick up the new PHP on their next run because they exec the path in the real directory. Rollback compares the two release trees and restarts an optional unit when that tree diff includes its files.

The worker binary is built in CI (`cargo build --release --locked -p vaak-worker` inside `debian:bookworm-slim`) and is not compiled on the server. The version commit does not rebuild it. The build job compiles the CI-green commit, which is the parent when the tip is only the version bump. That binary is the one that ships.

## Post-deploy canary

`api/bin/deploy-canary.php` runs at the end of the health check, as `www-data` through `sudo -n`, against the live tree. It needs no user token. It picks the admin account from `ap_users` and checks the paths that broke silently before:

- `home`: the Home timeline (`ap_masto_timeline_home_merged`) returns statuses.
- `federated`: the Federated timeline returns statuses.
- `local`: the Local timeline returns the instance's own public posts.
- `bsky_media`: of the newest Bluesky posts seen in the last 6 hours whose record has image blob refs, at least one reaches the card painter with an `https` image URL.
- `remote_poll`: the newest remote poll paints all of its options.
- `axum_home`, `axum_local`: Axum `/shadow/home-html` and `/shadow/local-html` answer 200 with HTML, and `admin_tl_html_axum_fetch` accepts it.

A check with nothing to test skips: no Bluesky image posts in the window, no remote polls, an empty instance, or an Axum cache miss (404, where PHP paints the cards itself). The script loads `/etc/mkultra/vaak.env` for names it did not inherit and defaults `AP_DB_DSN` to `pgsql:dbname=novalandia`. It does not store results or queue work itself. The render functions it calls may touch their own caches the way an ordinary page view does.

The canary is **warn-only** by default. A failure is printed in the deploy log and the release stays live. Set the repository variable `VAAK_CANARY_ENFORCE=1` (Settings → Secrets and variables → Actions → Variables) to roll back a release whose canary fails or cannot run. `VAAK_CANARY=0` skips it for one run. A release without the script, such as one older than this change, skips it.

Run it by hand on the server with:

```bash
sudo -u www-data php /srv/mkultra/html/api/bin/deploy-canary.php
```

Exit 0 is pass or skip, exit 3 is a failed check, and anything else means the canary itself did not run.

## Roll back

Run the same workflow with `action=rollback` and `rollback_to` set to a git SHA already under `/srv/mkultra/vaak-releases/releases/`, or to a version such as `0.8.45`. The environment approval still applies. Rollback rsyncs that release into the real directories, restarts, and health-checks. It does not run migrations, it does not move the git tag, and it does not touch the four canonical `api/` files.

From the server, the same command is:

```bash
bash /home/vaak-deploy/actions-runner/_work/VAAK/VAAK/deploy/remote/vaak-release-activate.sh rollback 0.8.45
```

The checked-out path depends on the runner layout. The workflow runs the script from its own checkout; the line above is the usual repository-runner work directory.

Stopping the Rust units entirely, and turning the PHP feature flags off, is still the cutover rollback in `rust/README.md`. That is a different operation from putting the previous release back.

## Scripts this replaces

These stay in the tree. They are not how production is deployed anymore:

- Ad hoc `scp` of `rust/target/release/vaak-worker` onto `/usr/local/bin/vaak-worker`, including the example in `rust/README.md`.
- Ad hoc `rsync` or `scp` of `api/` and `vaak/` from a local checkout.
- Archived `sync-vaak-public.sh`. That file is not in this repository; do not run a copy that still lives on a workstation.

These are not deploys of the VAAK app and this workflow does not replace them:

- `NovaLandia/update_site.sh` (Jekyll blog; not in this repo; must never delete `api/` or `vaak/`)
- `deploy_clearance.sh` (Clearance, separate tree)
- `deploy/vaak-postgres-backup.sh`, `deploy/vaak-disc3-backup.sh`, `deploy/vaak-backup-restore-drill.sh` ([restore drill](vaak-integrity-policy.md#restore-drill)), and their timers
- `deploy/vaak-integrity-check.sh`
- The systemd units and cron files under `deploy/` and `ops/`. Installing or changing a unit is still a root edit under `/etc/systemd/system`. This workflow does not copy unit files and it cannot `daemon-reload`.

## Local post permalinks

A local post’s address in the app is `/vaak/@{name}/{id}`, for example `/vaak/@shana_flux/eb1e9cc40f1996e6`. That path is only the human-facing page. The ActivityPub object id stays `https://mkultra.monster/users/{name}/notes/{id}`, and `/vaak/?view=status&object=…` keeps opening the same post. Remote posts stay on that query form.

PHP reads the path from the request URI, so a front server that already sends unknown `/vaak/…` paths to `vaak/index.php` and keeps the original URI needs no new rule. Production Caddy rewrites known `/vaak` paths into `index.php` query params, the same way `/vaak/users/{key}` becomes `?local_key=`. Add this next to that profile rewrite:

```
@vaak_local_status path_regexp vaakstatus ^/vaak/@([A-Za-z0-9_]+)/([A-Za-z0-9_-]+)/?$
rewrite @vaak_local_status /vaak/index.php?vaak_status_key={re.vaakstatus.1}&vaak_status_id={re.vaakstatus.2}&{http.request.uri.query}
```

## Remote profile paths

Remote and Bluesky profiles show in the address bar as `/vaak/@{user}@{host}` (ActivityPub) and `/vaak/@{handle}` or `/vaak/@did:plc:…` (Bluesky), for example `/vaak/@meeeeeoooaaawawawa@app.wafrn.net`. The app still uses `?view=remote_profile&actor=…` inside: a hard load of that form 302s to the short path when the account is known, and soft-nav pushes the path the profile shell names in `X-VAAK-Profile-Href`. `/vaak/@{key}` and `/vaak/@{key}@mkultra.monster` 302 to `/vaak/users/{key}`. An acct that is not cached yet is resolved with WebFinger for signed-in viewers only.

Production Caddy needs this next to the local status rewrite, or a reload of one of these paths is a 404:

```
@vaak_profile_ref path_regexp vaakprofile ^/vaak/@([A-Za-z0-9_.:@-]+)/?$
rewrite @vaak_profile_ref /vaak/index.php?vaak_profile_ref={re.vaakprofile.1}&{http.request.uri.query}
```

Remote and Bluesky posts work the same way: `/vaak/@{user}@{host}/{id}` and `/vaak/@{handle}/{rkey}`. `{id}` is the last segment of the object id, mapped back through the author's Create event (or Mastodon's `{actor}/statuses/{id}`), and a post only gets a short path when that maps back to the same object. The ref always holds `.`, `:` or `@`, so it never overlaps local `/vaak/@{key}/{id}` permalinks. Production Caddy uses `handle` blocks; add one beside the others:

```
@vaak_remote_status path_regexp vaakrstatus ^/vaak/@([A-Za-z0-9_-]*[.:@][A-Za-z0-9_.:@-]*)/([A-Za-z0-9_-]+)/?$
handle @vaak_remote_status {
	rewrite * /vaak/index.php?vaak_rstatus_ref={re.vaakrstatus.1}&vaak_rstatus_id={re.vaakrstatus.2}&{query}
	… same php_fastcgi lines as the @vaak_local_status block …
}
```

Bluesky custom feeds and DM threads have short paths too: `/vaak/feed/@{creator}/{rkey}` (list feeds `/vaak/list/@{creator}/{rkey}`) and `/vaak/dms/@{user}@{host}` (local peers `/vaak/dms/@{key}`). Bluesky DM conversations keep `?view=dms&bsky={convo}`, which is already short. One more `handle` block:

```
@vaak_pretty_app path_regexp vaakapp ^/vaak/(dms|feed|list)/@([A-Za-z0-9_.:@-]+)(?:/([A-Za-z0-9_.~:-]+))?/?$
handle @vaak_pretty_app {
	rewrite * /vaak/index.php?vaak_app_kind={re.vaakapp.1}&vaak_app_ref={re.vaakapp.2}&vaak_app_id={re.vaakapp.3}&{query}
	… same php_fastcgi lines as the @vaak_local_status block …
}
```

There is no nginx config in this repository. `NovaLandia/update_site.sh` is not in this repository. On the blog host it must exclude `api` and `vaak` without a trailing slash, and it must never delete those directories.

## Local checks

```bash
python3 deploy/test_bump_version.py
python3 deploy/test_require_green_ci.py
python3 deploy/test_release_commit.py
python3 deploy/test_restart_plan.py
python3 deploy/bump_version.py --check
bash deploy/assemble-release.sh --self-test
bash deploy/test_migrate_includes.sh
bash deploy/remote/vaak-release-activate.sh --self-test
```

Do not point those commands at a server.

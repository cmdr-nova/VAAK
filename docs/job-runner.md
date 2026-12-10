# Background job runner

`api/bin/job-runner.php` (unit `deploy/vaak-job-runner.service`) runs the Redis
job queue in `api/ap-jobs.php`: Mastodon's Sidekiq model in PHP. Queues are
taken in the order default, push, ingress, pull. `VAAK_JOB_SLOTS` (default 2)
jobs run at once, each as its own `php` process, and the whole process group
is killed at the job type's time limit. Failures retry with backoff; the last
200 dead jobs are kept.

While the runner has a fresh heartbeat (30 s), publish delivery, the action
queue, publish wakes, media warm, link preview warm and quote target warm go
through it. With no heartbeat they fall back to the old `nohup` spawns, so the
unit is safe to stop at any time.

## Install (root, after a release with the runner is deployed)

Releases don't ship `deploy/`, so the unit file and the integrity check come
from the repo. Copy the integrity check first: copies older than 0.128.0 flag
`job-runner.php` as a hung PHP worker 20 minutes after it starts.

```
curl -fsSL https://raw.githubusercontent.com/cmdr-nova/VAAK/main/deploy/vaak-integrity-check.sh \
  -o /usr/local/sbin/vaak-integrity-check.sh
chmod 0755 /usr/local/sbin/vaak-integrity-check.sh
curl -fsSL https://raw.githubusercontent.com/cmdr-nova/VAAK/main/deploy/vaak-job-runner.service \
  -o /etc/systemd/system/vaak-job-runner.service
systemctl daemon-reload
systemctl enable --now vaak-job-runner.service
sudo -u www-data php /srv/mkultra/html/api/bin/job-runner.php --status   # "runner: live"
```

Add `vaak-deploy ALL=(root) NOPASSWD: /usr/bin/systemctl restart vaak-job-runner.service`
to `/etc/sudoers.d/vaak-deploy` (or reinstall `deploy/vaak-deploy.sudoers`) so
deploys restart it. The runner loads `ap-jobs.php` once, so a changed job
registry only takes effect after that restart. Jobs it is running when it
restarts finish on their own. Without the sudoers line the deploy only warns.

Job output goes to `/var/log/mkultra/vaak-jobs.log` (`VAAK_JOB_LOG`).

## Turning it off

`systemctl disable --now vaak-job-runner`. Within 30 seconds the heartbeat
expires and every kick uses its old `nohup` path again.

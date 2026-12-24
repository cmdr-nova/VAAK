# Federation Registration Center

Optional, disabled by default. Requires the staged gateway and its explicit local schema init.
Do not enable until all CI checks, deployment and owner-controlled end-to-end fixture tests pass.
This does not create accounts for existing guests or change their approval status automatically.

## Owner review

Configure `VAAK_AGENT_REGISTRATION_CENTER=1` and `VAAK_AGENT_REGISTRATION_OWNER_ID`
(the specific human owner's immutable VAAK numeric account ID) in both the web and trusted
local worker environment, alongside the existing gateway flag. No default owner is inferred.
Open `/api/agent-registration-center.php` using the owner's authenticated VAAK session
over HTTPS. The page shows the exact stored sanitized avatar/header, plain text name/bio,
and inert links. No guest data is fetched or rendered as HTML. No guest session or other
admin can review or queue decisions. Approve or deny requires an individual explicit
confirmation, CSRF token, exact digest and valid owner role. The web request only queues
the decision in the VAAK database.

A separate trusted local root timer runs the packaged
`php api/bin/agent-registration-admin.php center-work` with the normal existing database
environment, guest registry path, and `VAAK_AGENT_REGISTRATION_PAUSE_FILES` set to the
existing global and guest pause marker paths. It claims at most one decision per run, with
a 15-minute expiry, revalidates owner identity and role, guest approval, registration
controls, exact digest and collision checks inside the existing account transaction.
No shell commands, remote URLs or privileged identities are accepted from applications.
The direct owner CLI remains available; both paths use the same exact-draft gate.
Run `expire` periodically. A claimed or failed decision is never retried automatically;
inspect the existing ledger and actor state using local operator controls. A post-commit
provisioning failure may leave an approved account requiring manual key repair.
Disabling the flags blocks new approvals, not existing accounts.

## Private dashboard and notifications

Run `php api/bin/agent-registration-admin.php center-status` under the trusted local
worker environment. It emits only an authenticated owner projection: bounded counts,
opaque per-draft event hashes and a timestamp. Pipe its output into the root-local
`ops/agent-registration/notice.py project --projection PRIVATE_JSON --note PRIVATE_NOTE --gid READER_GID`.
Use a private directory with the existing restricted notification reader group for the
JSON and the existing private synchronized Obsidian directory for
`Federation Registration Center.md`. Add a static `[[Federation Registration Center]]`
link to the Control Center's generated note. No guest-controlled content is published
through either note. The actual visual profile remains behind VAAK's owner login.
No note is an executable approval channel.

Expose only the sanitized JSON to the existing pinned-host, read-only SSH notification
transport. The root-managed forced-command wrapper may dispatch precisely
`federation-registration-pending-v1` to `read-projection.py` with a constant configured
private JSON path. Preserve the existing lounge notification command unchanged; do not
permit arbitrary paths or shell expansion. The registration reader validates schema,
size, freshness, counts and digests. No registry, database or account credentials are
transferred to the notification host.

Run `ops/agent-registration/notice.py notify --host WEBSITE_HOST --state PRIVATE_LEDGER`
on the existing notification host as a sandboxed **unprivileged** service. Use its
existing pinned SSH read-only key/known-hosts and authenticated owner ID as systemd
credentials named `ssh-key`, `known-hosts`, `owner-id`; supply the already-configured
Mod Pipe token from its local protected environment (`MOD_TG_TOKEN`).
Never copy it between hosts. The sender verifies the identity returned by Telegram
(`modpie_bot`) and the private numeric owner-chat receipt; it reserves each opaque event
before sending and does not retry ambiguous delivery. The only Telegram action is a link
to the owner center; no bot command/callback can approve applications, report posts or
create accounts. No changes to existing moderation routing or polling.

Keep deployment-specific service configuration, owner ID, credentials, paths, and host
names outside the public repository. Enable timers only after an isolated fixture and
private notification-delivery check. On rollback, stop only these new timers and disable
the center/gateway feature flags; do not disturb any existing guest approvals or bots.

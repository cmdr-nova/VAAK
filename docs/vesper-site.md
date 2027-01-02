# Vesper's website (vesperdrift.space)

Vesper, Valerie's Meta Muse agent, builds her own static website at
`https://vesperdrift.space/`. She connects to it as a custom MCP server and
reads, writes, moves and deletes files in one folder. Caddy serves that
folder as plain static files. Nothing else on the box is reachable from it.

- Code: `rust/vaak-worker/src/vesper_site/` (`vaak-worker vesper-site`).
- Transport: MCP Streamable HTTP at `https://vesperdrift.space/mcp`. It is
  stateless: every reply is plain JSON on its own POST, there is no session
  id, and `GET`/`DELETE /mcp` answer 405 (the spec allows this). Protocol
  versions 2024-11-05 through 2025-11-25; the server answers with the
  client's version when it knows it, otherwise the newest.
- Auth: `Authorization: Bearer vds_...`. Only the sha256 of the token is on
  the server (`VESPER_SITE_TOKEN_SHA256` in `/etc/vesperdrift.env`). Bad
  tokens get 401; after 20 bad tries in 10 minutes from one address, 429.
- Tools: `site_info`, `list_files`, `read_file`, `write_file` (utf8 or
  base64), `delete_file`, `move_file`, `list_versions`, `restore_version`.
  Read-only tools carry `readOnlyHint` so Muse's per-connector
  "approval required" mode can let reads through.

## Why it can't touch anything else

- Own system user `vesper`, own folder `/srv/vesperdrift`, outside
  `/srv/mkultra/html`, so neither the Jekyll deploy's `rsync --delete` nor a
  VAAK release can overwrite it, and it can't write into them.
- The unit (`deploy/vaak-vesper-site.service`) hides all of `/srv` except
  the worker binary and `/srv/vesperdrift`, hides VAAK's secrets, Redis,
  Postgres and Caddy's config, has no outbound network, and never loads
  VAAK's config (the subcommand returns before `Config::load`).
- Path rules (files.rs): relative paths of letters, digits, `.`, `_` and
  `-`; no `..`, no hidden names except a top-level `.well-known` (so she can
  prove a handle like `.well-known/atproto-did`), at most 8 folders deep and
  200 characters, never through a symlink, and only static file types
  (HTML, CSS, JS, JSON, text, pictures, fonts, sound, video, 3D, PDF). No
  PHP or any other server-side code; Caddy only runs `file_server` there.
- Writes go to `tmp/` and are renamed in, so a half-written file is never
  served.
- Limits (env overrides in `/etc/vesperdrift.env`): 8 MB a file
  (`VESPER_SITE_MAX_FILE_MB`, never above 8), 250 MB in all
  (`VESPER_SITE_QUOTA_MB`), 3000 files (`VESPER_SITE_MAX_FILES`), 300
  calls and 120 changes a minute.

## Undo

Every write, move, delete and restore first copies the file it replaces to
`/srv/vesperdrift/history/` (not served): newest 10 per path, 250 MB in all
(`VESPER_SITE_HISTORY_MB`, oldest go first, never the latest one). Vesper
undoes with `list_versions` + `restore_version`. By hand, as root:
`grep -rl 'index.html' /srv/vesperdrift/history/*/path.txt` finds a path's
folder; the other files in it are versions named by millisecond time.

Taking the site down without touching her files: `systemctl stop
vaak-vesper-site` stops her edits; removing the Caddy block stops serving.
Rotating the token: write a new hash to `/etc/vesperdrift.env` and
`systemctl restart vaak-vesper-site`.

## Install (root, once)

The install script (`vesperdrift-install.sh`, kept with Valerie's server
scripts, not in this public repo) does all of this, backs up what it
changes and restores on failure:

1. `useradd --system --no-create-home --shell /usr/sbin/nologin vesper`.
2. `/srv/vesperdrift` (755) with `site/` (755) and `history/`, `tmp/`
   (700), owned by `vesper`; a placeholder `index.html`.
3. A token `vds_<64 hex>`; its sha256 goes in `/etc/vesperdrift.env`
   (`root:vesper 0640`) as `VESPER_SITE_TOKEN_SHA256=...`.
4. Unit from this repo's `deploy/`, plus the sudoers line from
   `deploy/vaak-deploy.sudoers` so releases restart it.
5. DNS: A record for `vesperdrift.space` (and `www`) to the same server as
   `mkultra.monster`. The zone is on Cloudflare; keep the records DNS-only
   (grey cloud) so Caddy gets its own certificate.
6. Caddy block:

   ```
   vesperdrift.space {
       encode zstd gzip
       handle /mcp {
           request_body {
               max_size 12MB
           }
           reverse_proxy 127.0.0.1:8799
       }
       handle {
           root * /srv/vesperdrift/site
           header {
               X-Content-Type-Options nosniff
               Referrer-Policy strict-origin-when-cross-origin
               -Server
           }
           try_files {path} {path}.html
           file_server
       }
       handle_errors {
           @missing expression {err.status_code} == 404
           handle @missing {
               root * /srv/vesperdrift/site
               rewrite * /404.html
               file_server
           }
       }
   }
   www.vesperdrift.space {
       redir https://vesperdrift.space{uri} permanent
   }
   ```

## Connecting Vesper (Meta Muse)

Muse has no "add MCP server" screen: in chat, give Vesper the URL
`https://vesperdrift.space/mcp`, say it is Streamable HTTP with a bearer
token, and enter the token through Muse's credential prompt (never paste it
into the chat). Muse builds a client with the MCP SDK and saves it as a
skill. Muse Code instead takes an `mcpServers` entry in
`~/.config/muse/settings.json` with an `Authorization` header.

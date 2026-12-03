# Phosphor Icons web font 2.1.1 (self-hosted)

Copied from the npm package `@phosphor-icons/web@2.1.1` (MIT, see LICENSE),
the same files cdn.jsdelivr.net served before. `src/regular` and `src/fill`
only. Each `style.css` is the upstream file with the `.woff`, `.ttf` and
`.svg` fallbacks taken out of `@font-face`, since only the `.woff2` files
ship here.

Served from our own origin so the shell's two render-blocking stylesheets
no longer wait on a DNS + TLS handshake to a third-party CDN. To upgrade,
add a new versioned folder next to this one and switch the links in
api/ap-admin.php and api/ap-cmdr-nova.php.

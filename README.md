<p align="center"><img src="docs/images/banner.png" alt="WP MCP Tools" width="100%"></p>

<h3 align="center">Turn your WordPress site into an MCP server for AI assistants</h3>

<p align="center"><b>English</b> · <a href="README.vi.md">Tiếng Việt</a></p>

<p align="center">
  <a href="https://github.com/haitruonginfotech/wp-mcp-tools/releases"><img alt="release" src="https://img.shields.io/github/v/release/haitruonginfotech/wp-mcp-tools?color=0f766e"></a>
  <img alt="WordPress 6.9+" src="https://img.shields.io/badge/WordPress-6.9%2B-21759b">
  <img alt="PHP 7.4+" src="https://img.shields.io/badge/PHP-7.4%2B-777bb4">
  <img alt="MCP" src="https://img.shields.io/badge/MCP-OAuth%202.1-0f766e">
</p>

WordPress plugin that turns your site into a **dedicated MCP server** for AI assistants (Claude, ChatGPT, Cursor, VS Code and others). It registers WordPress **Abilities API** abilities for content, SCF/ACF fields, media, menus, options and theme files, and serves them through the official [WordPress MCP Adapter](https://github.com/WordPress/mcp-adapter), which is **bundled** in `vendor/`. Plugin management, plugin file editing and Elementor tools are available as opt-in groups.

- Endpoint: `/wp-json/wp-mcp-tools/mcp` (server id `wp-mcp-tools`)
- Tool names: `wpmcp-<tool>`, for example `wpmcp-list-posts`, `wpmcp-update-fields`
- Two sign-in methods: **OAuth 2.1** (browser sign-in and approve, recommended) and **Application Password** (Basic auth)
- Admin: **MCP Tools** menu → *Connection* (status, settings, connected apps, client setup, connection check) and *Tools* (group switches, tool list)
- Optional admin bar **MCP** menu (off by default; enable it in *Connection* settings; administrators only): status, **Turn MCP on/off**. When MCP is off, the MCP and OAuth endpoints return 404.

## Screenshots

Illustrations of the admin screens and a typical AI session (sample data).

**Connection:** status, endpoint, sign-in and settings at a glance.

![Connection screen](docs/images/connection.png)

**Tools:** one switch per tool group; risky groups stay off until you turn them on.

![Tools screen](docs/images/tools.png)

**In use:** an AI assistant edits the site through `wpmcp-*` tools; every write can be undone.

![AI assistant using the tools](docs/images/chat.png)

## Requirements

- WordPress 6.9+ (Abilities API in core), PHP 7.4+
- Nothing else. The MCP Adapter (0.7.3) is bundled. If the standalone MCP Adapter plugin, or another plugin that bundles it, is also active, the newest copy is used.
- Optional: Secure Custom Fields / ACF (enables the `fields` group), Elementor 4.x (enables the `elementor` group)
- OAuth needs pretty permalinks, and the web server must pass the `Authorization` header to PHP (the default WordPress `.htaccess` does)

## Install and connect

1. Install the release zip (*Plugins → Add New → Upload Plugin*) and activate **WP MCP Tools**. No other plugin is needed.
2. Open **MCP Tools → Connection** and pick a sign-in method:
   - **OAuth (recommended):** nothing to copy. The client registers itself, opens a page on your site where you log in and press **Approve**. Connected apps are listed under *Connected apps* with a *Sign out* button.
   - **Application Password:** press *Generate application password*. It is filled into the client snippets below and shown only once.
3. Choose your client (Claude Desktop, Claude.ai, Claude Code, Cursor, VS Code, ChatGPT, `npx mcp-remote`) and follow the steps.

Local sites (`*.local`, `localhost`, plain http): Claude.ai, ChatGPT and Claude Desktop connectors run in the cloud and cannot reach them. See *Claude Desktop and local sites*.

## Tool groups

Each group is a switch under *MCP Tools → Tools*. Groups marked **off** stay disabled until you enable them.

| Group | Tools |
|---|---|
| site | get-site-info, get-options, update-options, list-plugins, list-themes, get-update-status, diagnose |
| content | list-post-types, list-posts, get-post, create-post, update-post, replace-in-post, delete-post, duplicate-post, update-post-meta, list-page-templates, list-revisions, restore-revision |
| taxonomies | list-taxonomies, list-terms, create-term, update-term, delete-term, set-post-terms |
| fields (SCF/ACF) | list-field-groups, get-field-group, get-fields, update-fields |
| media | list-media, get-media, upload-media, create-upload-session, get-upload-session, upload-media-chunk, update-media, delete-media |
| menus | list-menus, get-menu, create-menu, add-menu-item, update-menu-item, delete-menu-item, assign-menu-location |
| theme (read) | list-theme-files, read-theme-file, search-theme-files |
| theme-write | write-theme-file, edit-theme-file, delete-theme-file, list-theme-backups, restore-theme-backup |
| plugin-read (**off**) | list-editable-plugins, list-plugin-files, read-plugin-file, search-plugin-files |
| plugin-write (**off**) | write-plugin-file, edit-plugin-file, delete-plugin-file, list-plugin-backups, restore-plugin-backup |
| manage (**off**) | activate-plugin, deactivate-plugin, install-plugin, update-plugin, delete-plugin, switch-theme, install-theme, update-theme |
| seo | audit-seo, audit-geo |
| security | check-integrity, scan-suspicious, site-health, file-watch-baseline, file-watch-check, security-login-history, list-activity (site group), export-audit-log, list-users, read-site-file, list-htaccess-history, diff-htaccess, run-site-probe |
| recovery (**off**) | restore-htaccess |
| elementor (needs Elementor 4.x) | Elementor's own abilities, named `elementor-<name>` |
| elementor-edit (needs Elementor) | elementor-get-tree, elementor-get-element, elementor-find, elementor-add-element, elementor-update-element, elementor-move-element, elementor-remove-element, elementor-duplicate-element, elementor-replace-text, elementor-batch, elementor-build-page, elementor-get-context, elementor-edit-post (classic V3 and atomic V4) |
| beaver-edit (needs Beaver Builder) | beaver-get-layout, beaver-get-node, beaver-find, beaver-edit-post |
| flatsome-edit (needs the Flatsome theme) | flatsome-get-layout, flatsome-get-node, flatsome-find, flatsome-edit-post |
| wpbakery-edit (needs WPBakery Page Builder) | wpbakery-get-layout, wpbakery-get-node, wpbakery-find, wpbakery-edit-post |
| litespeed (needs LiteSpeed Cache; off by default) | litespeed-get-settings, litespeed-update-settings, litespeed-purge |
| revslider (needs Slider Revolution 7) | revslider-list-sliders, revslider-get-slider, revslider-get-slide, revslider-find, revslider-edit-layers, revslider-update-slide, revslider-update-slider, revslider-duplicate-slide, revslider-duplicate-slider, revslider-trash-slider, revslider-clear-cache |
| wordfence (needs Wordfence) | wordfence-status, wordfence-list-issues, wordfence-list-blocks, wordfence-get-options, wordfence-block-ip, wordfence-unblock-ip, wordfence-allowlist, wordfence-update-issues, wordfence-update-options, wordfence-scan |
| searchconsole (off by default, needs Site Kit 1.190+) | search-performance, compare-performance |
| code-snippets (off by default, needs Code Snippets 4.1.1+) | code-snippets-read, code-snippets-write |
| geo-edit (off by default) | set-schema, add-faq, set-llms-txt, set-ai-crawlers; read side in group seo: get-schema, get-llms-txt, get-ai-crawlers |

Extend with your own tools:

```php
add_action( 'wpmcp_register_tools', function () {
    WPMCP_Registry::add( 'content', 'my-tool', array(
        'label'       => 'My tool',
        'description' => 'What it does.',
        'properties'  => array( 'id' => array( 'type' => 'integer' ) ),
        'required'    => array( 'id' ),
        'capability'  => 'edit_posts',
        'readonly'    => true,
        'callback'    => function ( array $input ) { return array( 'ok' => true ); },
    ) );
} );
```

Filters: `wpmcp_allowed_themes`, `wpmcp_editable_plugins`, `wpmcp_protected_options`.

## Connection problems

*MCP Tools → Connection → Connection check* runs a self-test from the admin screen, so it works even when no client can connect:

- Permalinks, HTTPS, the MCP route (must answer `401` with `WWW-Authenticate` when logged out), OAuth discovery and registration endpoints, security plugins, Cloudflare hints, URL mismatch.
- **Which plugin rejects REST requests.** The check runs the callbacks other plugins attached to `rest_authentication_errors`, `rest_pre_dispatch` and `rest_endpoints` as a logged-out visitor, and names the first plugin that rejects the request. Those callbacks really run, so run it deliberately.
- **Recent requests that reached WordPress** (time, endpoint, HTTP status, kind of credentials, shortened User-Agent; no IP address and never a secret). If a connector fails and nothing new is listed, the request was stopped *before* WordPress: Cloudflare, a WAF or the host firewall. If it is listed with 401 or 403, the cause is inside WordPress.

The same checks are available to MCP clients as the `diagnose` tool. Limit: a firewall or CDN that answers before WordPress runs is invisible to the plugin; the result prints `curl` commands to test from another network.

## Claude Desktop and local sites

Cloud connectors cannot reach `https://my-site.local`. Claude Desktop can instead start a small **local proxy** (`bin/wpmcp-proxy.cjs`, Node 18+, no dependencies) that forwards stdio to the site's MCP endpoint with Basic auth. See *Connection → Claude Desktop*:

- **Option A: one-click `.mcpb` extension.** Download, double-click. Claude Desktop asks for the site address, username and Application Password (kept by Claude Desktop; the password is **not** inside the file).
- **Option B: config file.** Download `wpmcp-proxy.cjs`, paste the generated JSON into `claude_desktop_config.json` and fix the path.
- Self-signed HTTPS is accepted only for `*.local`, `*.test`, `*.localhost`, `localhost` and `127.0.0.1`; other hosts stay verified unless you set `WPMCP_INSECURE_TLS=1`.
- Environment: `WP_URL`, `WP_USERNAME`, `WP_APP_PASSWORD`, optional `MCP_PROTOCOL_VERSION`, `WPMCP_INSECURE_TLS`, `MCP_LOG_FILE`.

This add-on is optional and removable (one class, one script).

## OAuth endpoints

| Endpoint | URL |
|---|---|
| Protected resource metadata (RFC 9728) | `/.well-known/oauth-protected-resource/wp-json/wp-mcp-tools/mcp` |
| Authorization server metadata (RFC 8414) | `/.well-known/oauth-authorization-server` |
| Dynamic client registration (RFC 7591) | `/wpmcp-oauth/register` |
| Authorize (login and consent, PKCE S256 required) | `/wpmcp-oauth/authorize` |
| Token (authorization_code, refresh_token with rotation) | `/wpmcp-oauth/token` |
| Revoke (RFC 7009) | `/wpmcp-oauth/revoke` |

An unauthenticated MCP request gets `401` with `WWW-Authenticate: Bearer resource_metadata="…"`. Access tokens last 1 hour, refresh tokens 30 days. Codes, tokens and client secrets are stored as SHA-256 hashes, and tokens are accepted only on the MCP route.

### WordPress in a sub-folder (for example `example.com/demo`)

A client that connects to `https://example.com/demo/wp-json/wp-mcp-tools/mcp` looks for its OAuth metadata at the **root of the host** (`/.well-known/oauth-protected-resource/demo/wp-json/wp-mcp-tools/mcp`), which belongs to the site at the root, not to `/demo`. Since v0.18.1 **the root site must run WP MCP Tools too** (v0.18.1 or newer): it answers that URL on behalf of `/demo` (resource `https://example.com/demo/wp-json/wp-mcp-tools/mcp`, issuer `https://example.com/demo/wpmcp-oauth`) and answers 404 to the issuer metadata URLs of `/demo`, so the client continues to `/demo/wpmcp-oauth/.well-known/...`, which `/demo` serves itself. Before this, the root site answered with its own metadata and the client refused the connection. The sub-folder is recognised by a folder with `wp-load.php` or `wp-config.php` under the document root, or a multisite sub-site; if PHP cannot see the document root, list it with `add_filter( 'wpmcp_subsite_prefixes', fn() => array( '/demo' ) );` on the root site. Update both sites, then reconnect the client. Application Password sign-in (no OAuth) needs none of this. Test: `php tests/subsite-wellknown.php`.

## File editing safety

**Theme files** (group `theme-write`):

- Only the active theme and its parent (filter `wpmcp_allowed_themes`).
- `realpath` checks block `..` and symlink escapes; only text file types can be written.
- Every write, edit and delete is backed up to `wp-content/wpmcp-backups/<theme>/` (last 20 per file; Apache access denied by `.htaccess`; **on nginx, block this path yourself**).
- PHP is syntax-checked without being run (`token_get_all` with `TOKEN_PARSE`), JSON is validated.
- After a PHP write the home page is requested; on HTTP 500 or a fatal error the change is rolled back automatically.
- `expected_hash` detects that a file changed since it was read. `DISALLOW_FILE_EDIT` turns every write tool off; writes need `edit_themes`.

**Plugin files** (groups `plugin-read` and `plugin-write`, both **off** by default). Plugin code runs on every request, so the rules are stricter:

- Writes only touch plugins you tick under *Tools → Editable plugins* (setting `editable_plugins`, filter `wpmcp_editable_plugins`). Reading works for any installed plugin once `plugin-read` is on.
- **WP MCP Tools itself can never be written, edited or deleted** through MCP (checked by folder name and by real path, so symlink aliases do not help).
- `realpath` containment inside `wp-content/plugins/<slug>`, symlinks refused, text file types only, `vendor/`, `node_modules/`, `.git/` and hidden files are read-only, 2 MB per write.
- Backups in `wp-content/wpmcp-backups/plugins/<slug>/`, PHP and JSON lint, rollback on a fatal error, conflict check. The main plugin file and `uninstall.php` cannot be deleted. Needs `edit_plugins`.
- Limit: the rollback check requests the home page only. A bug that breaks only wp-admin or one page is not detected; use `restore-plugin-backup`.

Both use one shared implementation, `includes/class-file-ops.php`.

## Plugin and theme management (group `manage`, off)

Activate, deactivate, install (wordpress.org slug only, no arbitrary zip URLs), update and delete plugins; switch, install and update themes. WP MCP Tools cannot deactivate, delete or update itself through this group; a fatal error after activate or switch is rolled back.

## Elementor

`includes/integrations/class-elementor.php` bridges **Elementor's built-in MCP module** (Elementor 4.3+; Pro adds site parts). It does not re-implement builder logic: Elementor's abilities are registered with Elementor's own code and added to the WP MCP Tools server, so one connection covers WordPress, SCF/ACF and Elementor.

**Limitation:** Elementor's own builder tools are gated to the **Atomic Editor (V4)**. For classic (V3) widgets and for fast bulk work, use the `elementor-edit` group below.

### Fast editing, classic and atomic (`elementor-edit`, v0.18.0)

`includes/abilities/class-elementor-edit.php` edits a page's element tree (`_elementor_data`) directly and treats every element kind alike: classic `section` / `column` / flex `container` with any widget (heading, button, image, form ...), and atomic `e-flexbox` / `e-div-block` with `e-*` widgets. Saving goes through Elementor's own document, so revisions, CSS regeneration and atomic validation still apply; a rejected change saves nothing.

The speed comes from doing a lot per call: `elementor-batch` runs many operations in one load and one save (all or nothing), and `elementor-build-page` creates a whole page, or replaces / appends to one, from a nested tree. An id written `@name` refers to an element created earlier in the same batch (`"ref":"name"`), so a layout can be built and filled without a round trip.

| Tool | Does |
|---|---|
| `elementor-get-tree` | Outline of a page (ids, types, text preview, nesting) and a `hash` for safe writes |
| `elementor-get-element` / `elementor-find` | One element in full / find by widget type, element type or text |
| `elementor-add-element` / `-update-element` / `-move-element` / `-remove-element` / `-duplicate-element` | Single edits |
| `elementor-replace-text` | Find and replace (plain or regex) in all text settings, e.g. a phone number or a domain |
| `elementor-batch` | A list of operations in one call |
| `elementor-build-page` | Create (draft by default) or rebuild a page from a tree |
| `elementor-get-context` | Read a post in ONE call: post info, SCF/ACF field values and the element tree (plus other posts such as a listing template) |
| `elementor-edit-post` | Change a post's SCF/ACF fields and its Elementor tree, and up to 5 other trees, in ONE call (checked first, all or nothing for the trees) |
| `beaver-get-layout` / `beaver-get-node` / `beaver-find` | Beaver Builder: outline of a page (rows, columns, modules with a text preview and a hash), one node's full settings, find by module type or text |
| `beaver-edit-post` | Beaver Builder: update settings, replace text, add / move / duplicate / remove nodes, plus SCF/ACF fields, in ONE call (all or nothing). Refused while the editor holds unpublished changes. Undo in Activity |
| `flatsome-get-layout` / `flatsome-get-node` / `flatsome-find` | Flatsome UX Builder: outline of a page (sections, rows, columns, elements with a text preview and a hash), one element's attributes, find by tag or text |
| `flatsome-edit-post` | Flatsome UX Builder: update attributes / content, replace text, add (whole trees at once) / move / duplicate / remove elements, plus SCF/ACF fields, in ONE call (all or nothing). Untouched shortcodes stay byte for byte. Undo in Activity |
| `wpbakery-get-layout` / `wpbakery-get-node` / `wpbakery-find` | WPBakery Page Builder: outline of a page (rows, columns, inner rows, elements with a text preview and a hash), one element's attributes (raw HTML / JS shown decoded), find by tag or text |
| `wpbakery-edit-post` | WPBakery: update attributes / content, replace text, add (whole trees; a row inside a column becomes `vc_row_inner`) / move / duplicate / remove elements, plus SCF/ACF fields, in ONE call (all or nothing). `css` given as plain declarations gets its `.vc_custom_` class; the design CSS is rebuilt. Changing `vc_raw_html` / `vc_raw_js` code needs `unfiltered_html`. Undo in Activity |
| `litespeed-get-settings` / `litespeed-update-settings` | LiteSpeed Cache: read settings (default: only those changed from the plugin default; keys and passwords hidden) and change several in ONE call, saved through the plugin itself so .htaccess and the cache are refreshed. Undo in Activity |
| `litespeed-purge` | LiteSpeed Cache: purge all, one URL, one post, or the object cache |
| `revslider-list-sliders` / `revslider-get-slider` / `revslider-get-slide` / `revslider-find` | Slider Revolution 7: list sliders, read a slider (settings by path), a slide with its layers (text, image, link), search layer texts |
| `revslider-edit-layers` | Slider Revolution: change layer text, image and link of one slide in one call (checked first, with Undo); other layer settings by dot path |
| `revslider-update-slide` / `revslider-update-slider` | Slider Revolution: slide title, state, order and settings; slider title, alias and settings (with Undo). Custom code, callback actions and form hooks are refused |
| `revslider-duplicate-slide` / `revslider-duplicate-slider` / `revslider-trash-slider` / `revslider-clear-cache` | Slider Revolution: copy a slide or slider, trash / restore a slider, clear its cache |
| `wordfence-status` / `wordfence-list-issues` / `wordfence-list-blocks` / `wordfence-get-options` | Wordfence: firewall mode, brute force protection, scan state and last result; scan issues; blocked IPs, lockouts, country and pattern blocks; the settings this group can change (the license key is never shown) |
| `wordfence-block-ip` / `wordfence-unblock-ip` / `wordfence-allowlist` | Wordfence: block an IP (never the caller's own or an allowlisted one), remove blocks and lockouts, list / add / remove allowlisted IPs and ranges (Undo) |
| `wordfence-update-issues` / `wordfence-update-options` / `wordfence-scan` | Wordfence: ignore, restore or delete scan issue records (files are never touched); change a safe set of settings, checked by Wordfence first, firewall cannot be switched off (Undo); start or stop a scan |
| `get-schema` / `get-llms-txt` / `get-ai-crawlers` | SEO / GEO (read): the JSON-LD printed for a post, the llms.txt this plugin serves (plus a suggestion built from the site), the robots.txt rules for AI crawlers |
| `set-schema` | SEO / GEO: add, replace or remove one JSON-LD block (FAQPage, HowTo, Article, Service, LocalBusiness, Product) on a post, from checked fields; no ratings or reviews. Undo in Activity |
| `add-faq` | AEO: a FAQ section and / or a direct answer at the top of a post, replaced on re-run, plus FAQPage JSON-LD; refuses page-builder pages. Undo in Activity |
| `set-llms-txt` / `set-ai-crawlers` | GEO: serve `/llms.txt` (own text or generated from the site, nothing written to disk) and allow / block AI crawlers (GPTBot, ClaudeBot, PerplexityBot...) in WordPress's robots.txt. Undo in Activity |

Elements use a short form: `{"widget":"heading","settings":{"title":"Hi"}}` for a classic widget, `{"widget":"e-heading","settings":{"title":"Hi","tag":"h1"}}` for an atomic one (plain values are wrapped into Elementor's typed props for e-heading, e-paragraph, e-button, e-image, e-youtube, `link`, `css_id`), `{"type":"container","children":[...]}` for layout. A full Elementor element (`elType`, `widgetType`, `settings`, `elements`) is accepted as is, and so are already-typed (`$$type`) values. Placement is checked before saving (for example a widget cannot sit at the page root or directly in a section).

Safety: `expected_hash` (from `elementor-get-tree`) refuses a write if the page changed since you read it; `dry_run` checks without saving; data that cannot be read is never overwritten. Access levels apply (drafts-only may change drafts only), the activity log records every write, and Undo restores the previous page data (pages up to 300 KB; a page created by `elementor-build-page` goes to the trash). Switch the group off under *Tools → Elementor edit (V3 + V4)*. Unit tests: `php tests/elementor-tree.php` and `php tests/elementor-edit-smoke.php`.

Switch it off under *Tools → Elementor*. If Elementor is not active, the group shows "Unavailable".

## Uploading local files

- **Upload link** (`create-upload-session`): returns a secret `upload_url`, valid 5 to 60 minutes and limited to N files; it closes after the first successful submit unless `multiple_submits` is true. Open it in a browser or let browser automation send the bytes, so large files never pass through the chat.
- **Chunked base64** (`upload-media-chunk`): for small files when no browser or HTTP client is available.
- `upload-media` with `url` imports a file that is already on a public URL.

## SCF/ACF value shape

`get-fields` (mode `raw`) and `update-fields` use the same name-keyed shape:

```json
{
  "hero_title": "Text",
  "hero_image": 123,
  "cta": { "text": "Contact", "url": "https://..." },
  "features": [ { "title": "Fast", "desc": "..." } ],
  "sections": [ { "acf_fc_layout": "text_block", "heading": "..." } ]
}
```

Repeater and flexible values **replace** all rows (a sub field missing from a row is cleared); group values are **merged**. Targets: post ID, `"option"`, `"term_5"`, `"user_1"`.

## Updates

- The plugin header `Update URI: https://github.com/haitruonginfotech/wp-mcp-tools` and `includes/class-updater.php` make WordPress read the latest **GitHub Release** (public API, no token, cached 6 hours). Only the built `wp-mcp-tools-X.Y.Z.zip` asset (it contains `vendor/`) is offered, and only from `github.com`.
- **Automatic updates (v0.9.5+):** the plugin turns on WordPress auto-updates for itself (*Connection → Settings → Automatic updates*, default on). WordPress checks twice a day, so this needs WP-Cron or a real cron. Other plugins are never touched. Turn it off to update by clicking *Update now*.
- Opening *Plugins* re-checks for updates when this plugin is missing from WordPress' list, for example right after a manual zip upload (at most once an hour). *Dashboard → Updates → Check again*, or `plugins.php?force-check=1`, forces a check.
- Sites older than v0.9.5 have none of this: install a newer zip once by hand.
- Tool `get-update-status` shows the installed version, the latest release, whether WordPress auto-updates the plugin, and the update history with its source (`auto`, `manual-click`, `manual-admin`, `manual-upload`, `wp-cli`, `detected`).
- Repository override for a fork: `define( 'WPMCP_UPDATE_REPO', 'owner/repo' );`. Disable completely: `define( 'WPMCP_DISABLE_UPDATER', true );`.

## Bundled MCP Adapter

`vendor/` is committed and shipped (`wordpress/mcp-adapter`, `wordpress/php-mcp-schema`, `automattic/jetpack-autoloader`). Upstream marks bundling the adapter as deprecated since 0.7.0; if a future version breaks it, install the standalone MCP Adapter plugin, which wins when it is newer. A GitHub workflow checks for new adapter releases every Monday, runs `tests/e2e.sh` and, if it passes, publishes a patch release automatically; otherwise it opens a pull request.

## Access levels

Each connection has an access level, set in *MCP Tools → Connection → Connected apps* (per OAuth app) and *Settings → Default access level* (Application Passwords and apps without their own level):

| Level | What the connection may do |
|---|---|
| Full | Everything the signed-in user's role allows (default). |
| Read-only | Only tools that read. Nothing on the site changes. |
| Drafts only | Reading, plus creating and editing drafts, uploads and terms. Publishing, scheduling, deleting, changing live posts, menus, options, themes and plugins are refused. |

A level can only take rights away; WordPress capability checks still apply. Elementor tools count as writes below Full, except those Elementor marks read-only. `get-site-info` reports the level in force.

## SEO, GEO and security checks (read-only)

Ask your AI to run these; all only read, and they report instead of fixing (the AI can then fix content with the normal tools). Turn the `seo` and `security` groups off on the Tools tab if you do not want them.

- **`audit-seo`**: site switches (search-engine visibility, permalinks, HTTPS, sitemap) and per-post checks (title and meta description length, own H1, images without alt text, internal links, noindex, featured image). Reads Yoast, Rank Math, SEOPress and AIOSEO fields. Scores and sorts posts worst first.
- **`audit-geo`**: AI-search readiness: `llms.txt`, robots.txt rules that block AI crawlers (GPTBot, ClaudeBot, PerplexityBot, Google-Extended...), JSON-LD on the home page, and per post signals (author, last update, question headings, a short direct answer at the top).
- **`check-integrity`**: compares WordPress core and wordpress.org plugin files with the official checksums; reports modified, missing and unknown files. Premium or custom plugins are listed as not verifiable. If wordpress.org cannot be reached the core result is `status: unverified` with a `reason` (`offline`, `no_published_checksums`, `http_error`) instead of a pass; checksums for the exact version are cached after the first online check. Pass the slug `wp-mcp-tools` to verify this plugin against the signed `checksums.json` shipped in official releases (`verified` / `modified` / `unverifiable`).
- **`scan-suspicious`**: PHP files in uploads, `.htaccess` PHP handlers in uploads, webshell-style code, unknown PHP files in the root, recently changed code files, new administrators, active plugins whose files are gone. These are indicators to review, **not an antivirus verdict**: legitimate code can match and malware can be missed. Use a dedicated scanner as well. Recently changed code files are grouped by directory (`dir`, `file_count`, `mtime_min`, `mtime_max`, `sample_files`; a plugin update shows as one group, `detail=true` returns every file). `.htaccess` files in uploads are classified (PHP handler = suspicious, `deny from all` / `php_flag engine off` = benign) with the quoted lines. Inactive themes are checked for risky code and unprotected REST/AJAX routes. The `preg_replace /e` check parses the real regex flags, and the plugin's own signature file is skipped.
- **`site-health`**: updates waiting, SSL expiry, WP-Cron lateness, free disk, debug settings and recent PHP fatal errors. Uptime cannot be measured from inside the site; use an external monitor.
- **Sign-in and administrator alerts** (*MCP Tools → Security*, tool `security-login-history`): keeps the last 100 administrator sign-ins and account changes (account, IP address, browser) and emails the watch recipients when an administrator signs in from an address that account has not used before, when an administrator is created or promoted, or when an administrator's password or email changes. Failed sign-ins are recorded in the audit trail (see below) and returned by `source=events`; with Wordfence installed the tool can also read its sign-in history. Country is shown only when Cloudflare reports it.
- **File change watch** (*MCP Tools → Security*, tools `file-watch-baseline` and `file-watch-check`): remembers size and time of code files (plugins, themes, mu-plugins, PHP in uploads, root PHP and `.htaccess`), checks once a day if you turn it on, shows an admin notice and can email the admin when something is added, changed or removed. Updates made through WordPress re-baseline automatically. The baseline now also stores SHA-256 of files up to 5 MB; `file-watch-check` returns per-file size, mtime and SHA-256 (plus the baseline hash for modified files), grouped by directory, with `detail=true` for the full list. Pair it with `check-integrity`.

## Activity log

*MCP Tools → Connection → Activity* lists the last 30 changes AI connections made: when, which app or Application Password, which tool, the target (an ID or name) and the result (`ok`, `error`, `refused`). Calls an access level stopped are listed as `refused`. Reading is not logged, and neither tool input, content, IP addresses nor credentials are stored (200 rows kept). The same list is available to an administrator's AI through the `list-activity` tool.

**Undo.** Rows for `update-post`, `replace-in-post`, `update-options`, `create-post` and `delete-post` (to the trash) have an *Undo* button that puts things back (an AI-created post goes to the trash, a trashed post returns with its old status). It is refused when the post or option was changed again afterwards, so a later human edit is never overwritten. The previous values of the last 20 changes are kept for 7 days. Other changes are logged but cannot be undone here.

**Alert.** When one connection is refused (access level or rate limit) 5 or more times within an hour, a warning appears in the WordPress admin for administrators, with a link to the Activity panel.

## File editing lock (`DISALLOW_FILE_EDIT`)

If the site sets `DISALLOW_FILE_EDIT` (in `wp-config.php` or a security plugin such as SiteGround Security), the theme and plugin file tools are off. *MCP Tools → Tools → File editing lock* (shown only when a theme or plugin write group is on and something blocks file editing) lifts it for 1, 4 or 24 hours. Only MCP tool calls are affected; the dashboard editors stay locked. Nothing in wp-config.php or in the security plugin is changed, so when the time ends, when you press *Lock again now*, or when this plugin is deactivated or deleted, the site is exactly as it was. While unlocked a red notice shows on every admin screen, and unlocking and locking are written to the Activity list. The `theme-write` / `plugin-write` groups must still be on. `DISALLOW_FILE_MODS` (installing, updating, deleting plugins) is not affected.

## Security

- Every tool checks a WordPress capability; the endpoint itself needs a signed-in user with at least the capability set in *Settings → Minimum capability*.
- OAuth: PKCE S256 is required, refresh tokens rotate, tokens are bound to the MCP route (a leaked token does not work against the rest of the REST API), and only hashes are stored.
- Rate limit: each connection may make 120 tool calls per minute by default (*Settings → Rate limit*, `0` = off), so a runaway AI loop stops by itself.
- `update-options` accepts `dry_run: true` to preview a change without saving, and never echoes the value of secret-looking options.
- Risky groups (`plugin-read`, `plugin-write`, `manage`) are off by default, and file writes honour `DISALLOW_FILE_EDIT`.
- The option that stores this plugin's settings is protected from `update-options`, so a client cannot switch groups back on by itself.
- No telemetry. Outbound requests: the update check to `api.github.com`, what you ask tools to do (installing from wordpress.org, importing a media URL), and loopback checks to your own site.
- Report vulnerabilities privately to the maintainer (Hai Truong IT) instead of in a public issue.

## Development

- Tests: `bash tests/e2e.sh` (needs PHP, the WordPress zip and the SQLite Database Integration zip); it installs a throw-away site and runs every test script.
- Release: bump `Version:` and `WPMCP_VERSION`, commit, push the tag `vX.Y.Z` (must match `WPMCP_VERSION`); `.github/workflows/release.yml` attaches `wp-mcp-tools-X.Y.Z.zip`.
- Local zip: `git archive --format=zip --prefix=wp-mcp-tools/ -o wp-mcp-tools-X.Y.Z.zip HEAD`.
- Versioning: patch (0.9.1) for fixes, minor (0.10.0) for features, major (1.0.0) for milestones. Every release is a git tag. Features live in their own class and file so they can be removed (see `AI/DECISIONS.md`).

## License

The source code of WP MCP Tools is released under the [MIT License](LICENSE) (from the next release; versions up to 0.18.1 were published as GPL-2.0-or-later and stay available under that license). The release zip bundles third-party libraries (WordPress MCP Adapter, PHP MCP Schema, Jetpack Autoloader) that keep their own license, GPL-2.0-or-later; see [NOTICE.md](NOTICE.md).

## Changelog

| Version | Date | Changes |
|---|---|---|
| 0.15.0 | 2026-11-10 | New read-only groups: `seo` (`audit-seo`, `audit-geo`) and `security` (`check-integrity`, `scan-suspicious`, `site-health`, `file-watch-baseline`, `file-watch-check`). New Security tab with a file change watch (daily check, admin notice, optional email, auto re-baseline after WordPress updates). Indicators for review, not an antivirus. |
| 0.15.1 | 2026-11-10 | Sign-in discovery for hosts whose web server blocks `/.well-known/` (static 404): the 401 now points to `/wpmcp-oauth/resource-metadata` and the issuer is `<site>/wpmcp-oauth`, so clients no longer fall back to another plugin's `/authorize` (seen with Royal MCP). New setting *Sign-in discovery* (Automatic / Path-based / Standard). |
| 0.15.2 | 2026-11-10 | Fix: with path-based sign-in discovery the `iss` returned after approval did not match the metadata issuer, so Claude refused the server. They are now identical in every mode; metadata also announces `authorization_response_iss_parameter_supported`. |
| 0.15.3 | 2026-11-10 | Security tab: email alerts are off by default and have a *Send to* field (several addresses separated by commas; empty = admin email); tooltips and short explanations for *Check now*, *Create/Reset baseline* and *Accept changes*. Diagnose and conflict check now test the metadata address clients actually use when sign-in discovery is path-based. |
| 0.15.4 | 2026-11-10 | Fix: `update-post` and `update-post-meta` refused SEO fields (`rank_math_title` …) with "Meta key not allowed" because the SEO plugin protects them. New setting *Extra meta keys AI may write* (default `rank_math_*`, `_yoast_wpseo_*`, `_aioseo_*`, `_seopress_*`); the user still needs permission to edit the post, and `_wp_*`, `_edit_lock`, `_thumbnail_id` can never be opened. |
| 0.15.5 | 2026-11-10 | Fix: the temporary file-editing unlock now also works when the lock is not the `DISALLOW_FILE_EDIT` constant, e.g. SiteGround Security's "Disable Themes and Plugins Editor" (option `sg_security_disable_file_edit`) or another plugin. Refused file tools now say why ("File editing is locked… unlock it in WP MCP Tools → Connection") instead of a bare "Permission denied", and the refusal is logged in Activity. While the unlock is open a red **MCP file editing UNLOCKED until …** button shows in the admin bar (dashboard and website) and `wpmcp-diagnose` warns. |
| 0.15.6 | 2026-11-10 | The *File editing lock* panel moved from the Connection tab to the Tools tab, under the group switches, and only shows when *Theme files (write)* or *Plugin files (write)* is on and something blocks file editing (or the unlock is still open). |
| 0.15.7 | 2026-11-10 | Security tab: real tooltips (a "?" icon and a bubble on hover or keyboard focus) for *Check once a day*, *Send an email…*, *Send to*, *Check now*, *Create/Reset baseline* and *Accept changes*. |
| 0.15.8 | 2026-11-12 | Local sites (Claude Desktop, Option B): the config snippet now contains the real path of the helper inside the plugin folder (no download, no placeholder) and sets `WPMCP_INSECURE_TLS=1` so the self-signed certificate is accepted; a warning appears if the path is not a Windows path (Docker/WSL). |
| 0.15.9 | 2026-11-12 | Local sites (Claude Desktop, Option B): when Local's certificate for the site is found (`%APPDATA%\Local\run\router\nginx\certs\<host>.crt`) the config gets `NODE_EXTRA_CA_CERTS` pointing to it; otherwise it keeps `WPMCP_INSECURE_TLS=1`. Filter `wpmcp_local_ca_cert`. |
| 0.15.10 | 2026-11-12 | Local HTTPS sites: the `npx mcp-remote` config (Claude Desktop Option B and the other clients) now has an `env` block so Node accepts the self-signed certificate (`NODE_EXTRA_CA_CERTS` with Local's CA file when found, else `NODE_TLS_REJECT_UNAUTHORIZED=0`). Sites on `*.local` / `*.test` always use the classic `/.well-known/` discovery (the loopback probe failed on the self-signed certificate and picked the path issuer). |
| 0.15.11 | 2026-11-12 | Sign-in discovery next to another OAuth layer (for example a theme that answers every `/.well-known/oauth-*` URL): the suffixed URLs that name this plugin (`/.well-known/oauth-authorization-server/wpmcp-oauth`, `/.well-known/openid-configuration/wpmcp-oauth`, `/.well-known/oauth-protected-resource/wp-json/wp-mcp-tools/mcp`) are now answered before such code runs, so `npx mcp-remote` and other strict clients no longer get the other layer's issuer. The `/.well-known/` check now also requires the plain authorization-server document to be ours, and its probe requests no longer trigger probes of their own. Reverts the 0.15.10 rule that forced `/.well-known/` discovery on `*.local` sites. The conflict hint now mentions the active theme. |
| 0.15.12 | 2026-11-12 | Diagnose names the source of a sign-in conflict: besides plugins and mu-plugins it now finds a **theme** that answers `/.well-known/oauth-authorization-server`, and shows the file (for example `themes/bespoke-main/inc/mcp-oauth.php`). New informational row `oauth_root_shadowed` when WP MCP Tools works through its own issuer path because another component owns the standard address. |
| 0.16.0 | 2026-11-12 | **Signed updates.** Every release zip can carry a detached RSA-SHA256 signature (`wp-mcp-tools-X.Y.Z.zip.sig`). When the plugin bundles a public key (`includes/release-public.pem`), WordPress downloads the zip, checks the signature and refuses to install an unsigned or tampered file (clear error, nothing changed). New `bin/gen-signing-key.sh` (one-time key pair) and `bin/sign-release.sh`; both release workflows sign when the secret `WPMCP_SIGNING_KEY` is set and stop if the key file exists but the secret is missing. `get-update-status` shows `signed_updates`. Emergency override: `define( 'WPMCP_ALLOW_UNSIGNED_UPDATES', true );`. No public key bundled = behaves as before. |
| 0.20.0 | 2026-11-30 | **Tidier admin:** the screen is split into submenu entries (Connection, Tools, Activity, Security); Activity has its own screen and rarely used settings sit under *Advanced settings*. **Diagnose** recognises Security Ninja and explains how to stop its failed-login ban (Firewall > IP Management). **License:** the plugin's own code is now MIT (`LICENSE`). Bundled libraries keep GPL-2.0-or-later, listed in `NOTICE.md`. Plugin header and `composer.json` updated. **Fewer round trips:** `elementor-get-context` reads post + ACF fields + element tree (and e.g. the listing template) in one call; `elementor-edit-post` writes ACF fields and Elementor operations on the post and on up to 5 other posts in one call, so one prompt needs one approval instead of five. **Beaver Builder:** new group `beaver-edit` (`beaver-get-layout`, `beaver-get-node`, `beaver-find`, `beaver-edit-post`) for pages built with Beaver Builder, with Undo. |
| 0.30.0 | 2026-12-02 | **Flatsome / UX Builder:** new group `flatsome-edit` (`flatsome-get-layout`, `flatsome-get-node`, `flatsome-find`, `flatsome-edit-post`) for pages built with the Flatsome theme's UX Builder (shortcodes in the page content), with Undo. |
| 0.30.1 | 2026-12-02 | **Fix:** the *Beaver Builder edit* and *Flatsome UX Builder edit* switches on the Tools screen were not saved (they switched themselves off again). Both groups are now remembered. |
| 0.31.1 | 2026-12-02 | **LiteSpeed Cache:** new group `litespeed` (off by default; `litespeed-get-settings`, `litespeed-update-settings`, `litespeed-purge`): read and change LiteSpeed Cache settings the way its Settings screen does, and purge the cache. API keys and passwords are never shown or changed. Undo supported. |
| 0.31.2 | 2026-12-03 | **Sign-in and administrator alerts:** emails the watch recipients when an administrator signs in from a new IP address, when an administrator is created or promoted, or when an administrator's password or email changes; keeps the last 100 events; new read-only tool `security-login-history` (also reads Wordfence's sign-in history). **Tools tab:** *Reset to default* button (with confirmation). **Activity tab:** *Clear activity* button (with confirmation). |
| 1.41.3 | 2026-12-24 | **Rank Math score computed on the server.** Rank Math calculates its 0-100 score in the browser and only saves it when a post is saved in its editor, so the saved number was stale after changes made through MCP (a post showing 73 in the editor returned 6). `get-seo` now returns `seo_score_estimate`: the same tests and points as the Rank Math 1.0.x analyzer, run in PHP, with `estimated_score` and the failing tests and what to fix (`detail=true` lists every test). It is an estimate and can differ by a few points from the editor. `seo_score` (the saved number) now has a `status`: `current`, `stale` (post changed after the save), `unknown` or `none`. New read-only `rank_math` block: Free/PRO edition and versions, all focus keywords, pillar content, primary category, schema types, Twitter card, advanced robots, Content AI score. `audit-seo` flags a missing focus keyword and a low estimated score. |
| 1.41.2 | 2026-12-21 | **Admin screen tidy-up.** The Security tab is split into three sections (File change watch, Site recovery, Alerts and logs) instead of one long page. New look for checkboxes and a styled dropdown list that replaces the browser's popup. The client chips (Claude, Cursor, VS Code, ChatGPT, npx) show their icons instead of initials. No change to behaviour. |
| 1.41.0 | 2026-12-21 | **Tracing a broken site.** Built for the case where the home page works and every other page answers 404 after a rewrite or `.htaccess` change, with nothing logged. (1) The audit trail now records **Save Permalinks** (user, IP, time; also when nothing changed), changes to `permalink_structure`, `category_base`, `tag_base`, `page_on_front` and `show_on_front`, and hard rewrite flushes. (2) **`.htaccess` history**: a snapshot of `.htaccess` (home folder and wp-content) on every content change, newest 20 kept, found by an hourly hash check, so edits made over FTP or a File Manager are caught too; tools `list-htaccess-history`, `diff-htaccess` (secrets masked) and `restore-htaccess` (new group `recovery`, **off by default**; dry run first, confirmation and a hash needed, the current file is saved first, the home page is checked afterwards and the old file is put back if it broke). (3) **Sample page check** every hour: the home page plus a page, a post, a custom post type and an archive; home page fine but a sub-page 404 gives an audit row and one email (not repeated for 24 hours); tool `run-site-probe`; it reports only and never fixes. (4) **On by default**: the daily file watch is switched on and a first baseline is taken after install or update (marked *not confirmed clean*); settings you saved are never changed. (5) `export-audit-log` and `site-health` return `logging_since`, so "no events" can be told from "not logging yet"; `site-health` also reports a failing sample check, an unconfirmed baseline, a switched-off audit trail and an `.htaccess` change by an unknown author. |
| 1.40.1 | 2026-12-17 | **`get-seo` returns the Rank Math score.** With Rank Math active, the result has `seo_score`: `score` (0-100, from post meta `rank_math_seo_score`) and a `note`. Rank Math calculates this score in the post editor, so it is the value from the last save there: `null` for a post never saved in the editor, and possibly out of date after changes made through MCP. The score is not calculated by this plugin. |
| 1.40.0 | 2026-12-14 | **Bundled MCP Adapter updated 0.7.2 → 0.7.3** (Jetpack autoloader 6.0.2 → 6.0.4). Also includes the Diagnose change below. **Diagnose finds a dropped `Authorization` header.** New check `authorization_header`: when the web server (Apache running PHP as CGI/FastCGI, some proxies) does not pass the header to PHP, a client signs in successfully and then keeps asking to sign in again, because every request carrying the token is answered 401. Diagnose now says so and gives the `.htaccess` rule to add (plain permalinks write no `.htaccess`, so it has to be created). The *last requests* list also recognises a token the server exposes only through `getallheaders()`. |
| 1.35.6 | 2026-12-10 | **Audit trail and read-only forensics:** changes from any source (plugin/theme install, update, activate, delete, theme switch, user and role changes, siteurl/home/admin_email/default_role) and every sign-in and failed sign-in are logged (UTC, user, IP, result; no passwords or request bodies); `list-activity` gets `source`, `since`, `until`; `security-login-history` `source=events`; new `export-audit-log`, `list-users`, `read-site-file`; theme tools read inactive themes; retention setting (default 90 days). **Scanner:** no false `preg_replace /e` or own-signature hits, `.htaccess` classification, inactive-theme checks, results grouped by directory; `check-integrity` reports `unverified` with a reason when offline and verifies the plugin itself via signed `checksums.json`; `file-watch-check` returns size, mtime and SHA-256. |
| 1.35.5 | 2026-12-08 | **Search Console:** new group `searchconsole` (off by default): `search-performance` and `compare-performance` (clicks, impressions, CTR, position by date, query, page, country, device; up to 5 reports per call) through your own Google Site Kit connection, cached for an hour. **Code Snippets:** new group `code-snippets` (off by default): `code-snippets-read` and `code-snippets-write` (create and edit drafts, deactivate, trash, restore, delete). MCP can never activate a snippet, active snippets cannot be edited, PHP is syntax-checked first, only trashed snippets can be deleted. **Security:** page-builder writes (Elementor, Flatsome, Beaver Builder) by an account without `unfiltered_html` can no longer add scripts, iframes or event handlers. |
| 1.34.5 | 2026-12-07 | **Admin bar menu is now optional:** new setting "Show MCP in the top admin bar", off by default (it used to always show). The red "file editing unlocked" button still shows while the lock is open. |
| 1.34.4 | 2026-12-07 | **Bundled MCP Adapter updated 0.7.1 → 0.7.2** (adds the ability permission checker; Jetpack autoloader 6.0.2). Includes the `geo-edit` group from 0.34.4. |
| 0.34.4 | 2026-12-07 | **SEO / GEO write:** new group `geo-edit` (off by default): `set-schema` (JSON-LD: FAQPage, HowTo, Article, Service, LocalBusiness, Product), `add-faq` (FAQ section and direct answer at the top of a post), `set-llms-txt` (serves `/llms.txt`, own text or generated), `set-ai-crawlers` (allow / block AI crawlers in robots.txt); read tools `get-schema`, `get-llms-txt`, `get-ai-crawlers` in group `seo`. Undo for post content, schema, llms.txt and crawler rules. |
| 0.34.3 | 2026-12-07 | **Wordfence:** new group `wordfence` (`wordfence-status`, `wordfence-list-issues`, `wordfence-list-blocks`, `wordfence-get-options`, `wordfence-block-ip`, `wordfence-unblock-ip`, `wordfence-allowlist`, `wordfence-update-issues`, `wordfence-update-options`, `wordfence-scan`) to read firewall / scan state, issues and blocks, and block IPs, manage the allowlist, handle issues, change safe settings and start or stop a scan, through Wordfence's own classes; with Undo for settings and the allowlist. |
| 0.33.3 | 2026-12-07 | **WPBakery Page Builder:** new group `wpbakery-edit` (`wpbakery-get-layout`, `wpbakery-get-node`, `wpbakery-find`, `wpbakery-edit-post`) to read and edit pages built with WPBakery (rows, columns, inner rows, elements, `css` design classes, raw HTML/JS with `unfiltered_html`), with Undo. |
| 0.32.3 | 2026-12-07 | **Fix:** sign-in with Claude.ai failed with "Couldn't register with the sign-in service" on sites that run with `WP_DEBUG` on, because PHP notices from other plugins were printed in front of the OAuth discovery JSON. The plugin now stops error display for sign-in and MCP URLs, discards stray output before sending JSON, and *Diagnose* reports `oauth_json_polluted` when a sign-in document is not valid JSON. Filter `wpmcp_suppress_error_output` turns the guard off. **Slider Revolution:** new group `revslider` (needs Slider Revolution 7; `revslider-list-sliders`, `revslider-get-slider`, `revslider-get-slide`, `revslider-find`, `revslider-edit-layers`, `revslider-update-slide`, `revslider-update-slider`, `revslider-duplicate-slide`, `revslider-duplicate-slider`, `revslider-trash-slider`, `revslider-clear-cache`): read sliders, slides and layers; change layer text, images and links and slide / slider settings with Undo. Custom code, callback actions and form hooks are not changed. |
| 0.18.1 | 2026-11-13 | **Sub-folder installs.** A WordPress in `/demo` could not be connected with OAuth when the site at the host root also ran the plugin: the root answered `/.well-known/oauth-protected-resource/demo/...` with its own metadata. The root site now answers it for `/demo` (when `/demo` is a WordPress folder or multisite sub-site) and answers 404 to the issuer metadata URLs of `/demo`, so clients continue to the metadata `/demo` serves itself. |
| 0.18.0 | 2026-11-13 | **Fast Elementor editing, classic and atomic.** New group `elementor-edit` with 11 tools (`elementor-get-tree`, `-get-element`, `-find`, `-add-element`, `-update-element`, `-move-element`, `-remove-element`, `-duplicate-element`, `-replace-text`, `-batch`, `-build-page`) that edit the element tree directly: classic section / column / container widgets and atomic e-flexbox / e-div-block / e-* widgets alike, many changes in one call, short element descriptions, `@ref` links inside a batch, `expected_hash` conflict guard, `dry_run`. Saved through Elementor's own document; honours access levels, the activity log and Undo. |
| 0.17.0 | 2026-11-12 | **Typed SEO tools.** `get-seo` (group SEO, on) and `update-seo` (new group **SEO fields (write)**, off by default) read and set title, description, focus keyword, canonical, noindex, nofollow and social title/description/image of a post under common names, translated to the active plugin: Yoast SEO, Rank Math, SEOPress (post meta) or All in One SEO (its post model; written through the plugin's own class, not yet tested against the real plugin). Honours access levels (drafts-only may change drafts only), the activity log and Undo (Yoast, Rank Math, SEOPress). |
| 0.14.0 | 2026-11-06 | Temporary unlock of `DISALLOW_FILE_EDIT` for MCP file tools (1/4/24 hours), with a red admin notice, activity log entries and automatic relock; nothing in the security plugin or wp-config.php is changed. Deactivating clears the unlock; `uninstall.php` removes the add-on options. |
| 0.13.0 | 2026-11-06 | Undo button in the Activity panel (posts, options, AI-created posts, trashed posts; refused if changed again since). Admin warning when one connection is refused 5+ times in an hour; rate-limit hits are logged once a minute. |
| 0.12.0 | 2026-11-06 | Activity log: every change an AI connection makes (and every call an access level refused) is listed in the admin and through the new `list-activity` tool. No content, input or IP is stored. |
| 0.11.1 | 2026-11-06 | Rate limit per connection (default 120 tool calls a minute, adjustable, `0` = off). `update-options` gets `dry_run` and no longer returns old or new values of secret-looking options. |
| 0.11.0 | 2026-11-06 | Access levels per connection: Full, Read-only or Drafts only, set per OAuth app and as a default for Application Passwords. Drafts only lets an AI write drafts, uploads and terms but not publish, delete or touch live content, menus, options, themes or plugins. `get-site-info` reports the level. |
| 0.10.6 | 2026-11-06 | Connection check names plugins that answer the sign-in discovery document (`/.well-known/oauth-authorization-server`) instead of WP MCP Tools, and lists other active MCP-related plugins. Such a conflict makes a client sign in somewhere else and then fail with "Authorization failed". |
| 0.10.5 | 2026-10-30 | Fix: the copy boxes in *Connect your AI client* showed light text on a light background (since 0.10.0). The Connection check commands use their own style now. |
| 0.10.4 | 2026-10-30 | OAuth: registration accepts at most 5 redirect URIs of 512 characters; the consent page shows the full redirect URI and says the app name is unverified. Claude Desktop proxy refuses plain `http://` to a remote site (would send the Application Password unencrypted). |
| 0.10.3 | 2026-10-30 | **Security release, update recommended.** An OAuth access token could reach the whole REST API through a `rest_route` value in a POST body; it is now confined to the MCP route. Also: publishing and author changes check the user's capabilities, protected post meta needs `edit_post_meta`, password-protected and non-public posts are not readable by low-privilege users, taxonomy tools check per-taxonomy capabilities, protected-option and secret-option checks are case-insensitive and cover `user_roles`, and the updater only accepts a zip from this repository's release downloads. |
| 0.10.2 | 2026-10-30 | Connection check lists the last MCP and OAuth requests that reached WordPress; `diagnose` reports when the last one arrived. |
| 0.10.1 | 2026-10-30 | Names the plugin that rejects REST requests (shown in Connection check and `diagnose`). |
| 0.10.0 | 2026-10-30 | New **Connection check** panel: run the self-test from the admin screen, without an MCP client. |
| 0.9.5 | 2026-10-30 | The plugin turns on auto-updates for itself (switch in Connection); the twice-daily WordPress check always asks GitHub. |
| 0.9.4 | 2026-10-28 | Fix: after a manual zip upload the plugin vanished from WordPress' update list for up to 12 hours; opening *Plugins* now re-checks. |
| 0.9.3 | 2026-10-28 | Claude Desktop panel moved below *Connect your AI client*. |
| 0.9.2 | 2026-10-28 | Fix: unreadable text on link-style buttons such as *Download .mcpb*. |
| 0.9.1 | 2026-10-28 | Theme and plugin file tools share one implementation. `nosniff` on the upload route, diagnose loopback honours `https_local_ssl_verify`, `.mcpb` builder fix for command-line contexts, wording cleanup, new tests. |
| 0.9.0 | 2026-10-28 | **Claude Desktop and local sites:** stdio proxy, one-click `.mcpb` extension, config snippet. |
| 0.8.0 | 2026-10-28 | **Plugin file tools** (`plugin-read`, `plugin-write`, off by default, allowlist of editable plugins). |
| 0.7.1 | 2026-10-27 | Redesigned sign-in, error and upload pages (dark mode, mobile). |
| 0.7.0 | 2026-10-27 | `get-update-status` and update history, `diagnose`, `manage` group (off by default). Fix: a capability string equal to a PHP function name was called as a function. |
| 0.6.0 | 2026-10-23 | **Elementor bridge:** Elementor 4.x's own MCP abilities on the same server. |
| 0.5.0 | 2026-10-23 | **Self-update from GitHub Releases**; weekly automatic MCP Adapter releases. |
| 0.4.0 | 2026-10-22 | **MCP Adapter 0.7.1 bundled**: one plugin to install. |
| 0.3.1 | 2026-10-14 | Admin screen redesign and new icon. |
| 0.3.0 | 2026-10 | Local file uploads (upload link, chunked base64). |
| 0.2.0 | 2026-09 | **OAuth 2.1 server** (discovery, dynamic registration, PKCE, refresh rotation), Application Password generator, top-level admin menu. |
| 0.1.0 | 2026-09 | First version: content, taxonomy, SCF/ACF, media, menu, option and theme-file tools; dedicated MCP server. |

Dates for 0.1.0 to 0.3.0 are approximate.

## Audit trail (read-only forensics)

Changes made outside MCP are recorded in a small table (`wpmcp_audit`): plugin/theme install, update, activate, deactivate and delete, theme switch, user register / profile / role / delete, changes to `siteurl`, `home`, `admin_email`, `users_can_register`, `default_role`, plus every login and failed login (time in UTC, user, IP, truncated user agent, result). Passwords, hashes, tokens and request bodies are never stored.

- `list-activity` takes `source` (`mcp` default, `wordpress`, `all`), `since`, `until`.
- `security-login-history` with `source=events` reads the login log (`since`, `ip`, `user`, `only_failed`); Wordfence data is still shown when available.
- `export-audit-log` exports the log as JSON (`category`, `since`, `until`, `kind`, `ip`, `user`, `limit`, `offset`).
- `list-users` lists accounts with masked email, roles, registration date, last login and active session count (never hashes or tokens).
- `read-site-file` reads a few top-level files read-only (root `*.php`, root and uploads `.htaccess`, PHP in uploads; `list=root|uploads` lists them) up to 256 KB with SHA-256. `wp-config.php`, `.env`, keys, SQL dumps and backups are refused; every read is logged.
- `list-theme-files`, `read-theme-file` and `search-theme-files` can read any installed theme, including inactive ones; writing is unchanged.

Settings are in *MCP Tools → Security → Audit trail*: enable, retention (default 90 days, at least 5000 rows kept), record IP on/off and trusted proxies. The filter `wpmcp_audit_config` overrides them. Old rows are pruned daily.

## Tracing a broken site (1.41.0)

When the home page loads but other pages answer 404, the cause is usually a rewrite rule or `.htaccess` change. These features leave a trail so you can see when it happened and, where WordPress saw it, who did it. All of them record only what changed (names, times, hashes, line counts), never passwords, tokens or request content, and a logging error never stops the site.

- **Permalinks and rewrite (audit trail).** Every press of *Save Permalinks* is recorded (`permalinks_saved`: user, IP, time, which options changed, or "no value changed"). Changes to `permalink_structure`, `category_base`, `tag_base`, `page_on_front` and `show_on_front` are recorded as `option_changed`. A hard flush that rewrites `.htaccess` is noted with the plugin, theme or admin page that asked for it (`rewrite_flushed`). Read it with `export-audit-log` (`kind=permalinks_saved`, `rewrite_flushed`, `option_changed`).
- **`.htaccess` history** (*MCP Tools → Security*). Snapshots of the home-folder and wp-content `.htaccess`, newest 20 per file, taken when WordPress sees a change and by an hourly check. A change found by the hourly check is logged as `htaccess_changed` with **author unknown**: WordPress cannot tell who edited a file over FTP or a File Manager, and the log does not guess. Snapshots are stored in `wp-content/wpmcp-backups/htaccess-<random>/` as PHP-guarded, encoded files, with a deny `.htaccess` for Apache. **On Nginx also block `/wp-content/wpmcp-backups/` in the server config**, as for the other backups.
  - `list-htaccess-history` lists versions; `diff-htaccess` compares two versions or one against the current file (secret values such as `SetEnv`, `AuthUserFile`, passwords, tokens and keys are masked in the output).
  - `restore-htaccess` is in its own group, `recovery`, **off by default**. It starts as a dry run and returns `current_sha256`; to write, call again with `dry_run=false`, `confirm=true` and that hash. The current file is saved first, the home page is requested afterwards, and if it no longer loads the previous file is put back.
- **Sample page check** (*MCP Tools → Security*). Every hour the site requests its home page and a page, a post, a custom post type and an archive. Home page fine and a sample page 404 (or a 200 page that is the 404 template, confirmed by a second request) writes `site_probe_failed` and sends one email to the file-watch recipients (the admin email by default), with the failing paths, the latest `.htaccess` changes and recent permalink events. It is not repeated for 24 hours; recovery is logged as `site_probe_recovered`. `run-site-probe` runs it on demand without email. It only reports; it never changes the site.
  - *Limits.* The request comes from the site to itself (loopback); some hosts, firewalls, Cloudflare or Basic Auth block it, and then the result is `skipped`, not an alarm. WP-Cron runs only when the site gets visits (or a real cron calls `wp-cron.php`), so a quiet site is checked late. A page cache can serve a good copy of a page the server can no longer route. A total outage cannot be seen from inside the site: use an external uptime monitor and point it at a sub-page, not only the home page.
- **On by default.** After install or update the daily file watch is switched on (email stays off) and the first baseline is taken a few seconds later. That baseline may already contain a change, so it is marked **not confirmed clean** in `file-watch-check`, `site-health` and the Security tab until you press *Reset baseline* (or run `file-watch-baseline`) while the site is known to be clean. A watch you saved earlier, including one you switched off, is never changed. The sample page check and the `.htaccess` history are also on by default and can be switched off in the Security tab.
- **`logging_since`.** `export-audit-log` and `site-health` return when each recorder started (audit trail, permalink audit, `.htaccess` history, sample page check, file watch baseline), the oldest row kept and the retention. A period before those dates, or before the oldest row, means "not recorded", not "nothing happened".

Tests: `php tests/rewrite-trace-smoke.php`.

<p align="center">
  <img src="symfony/public/img/prismarr/prismarr-logo-horizontal.png" alt="Prismarr" width="420">
</p>

<p align="center">
  <strong>One dashboard for your self-hosted media stack.</strong>
</p>

<p align="center">
  <a href="https://github.com/Shoshuo/Prismarr/releases"><img src="https://img.shields.io/github/v/release/Shoshuo/Prismarr?label=release&color=6366f1" alt="Latest release"></a>
  <a href="https://github.com/Shoshuo/Prismarr/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/Shoshuo/Prismarr/ci.yml?branch=main&label=CI" alt="CI"></a>
  <a href="https://hub.docker.com/r/shoshuo/prismarr"><img src="https://img.shields.io/docker/pulls/shoshuo/prismarr?color=2496ED&logo=docker&logoColor=white" alt="Docker pulls"></a>
  <a href="https://hub.docker.com/r/shoshuo/prismarr"><img src="https://img.shields.io/docker/image-size/shoshuo/prismarr/latest?color=2496ED&logo=docker&logoColor=white" alt="Image size"></a>
  <a href="https://github.com/Shoshuo/Prismarr"><img src="https://img.shields.io/github/stars/Shoshuo/Prismarr?style=flat&color=f59e0b" alt="Stars"></a>
  <a href="https://github.com/Shoshuo/Prismarr/commits/main"><img src="https://img.shields.io/github/last-commit/Shoshuo/Prismarr?color=6366f1" alt="Last commit"></a>
  <a href="https://discord.gg/wd4hwU3jTF"><img src="https://img.shields.io/badge/Discord-join-5865F2?logo=discord&logoColor=white" alt="Discord"></a>
  <a href="https://buymeacoffee.com/shoshuo"><img src="https://img.shields.io/badge/Buy%20Me%20a%20Coffee-support-FFDD00?logo=buymeacoffee&logoColor=black" alt="Buy Me a Coffee"></a>
</p>

<p align="center">
  <a href="https://github.com/Shoshuo/Prismarr/blob/main/LICENSE"><img src="https://img.shields.io/badge/license-AGPL--3.0-blue" alt="AGPL-3.0"></a>
  <img src="https://img.shields.io/badge/PHP-8.4-777BB4?logo=php&logoColor=white" alt="PHP 8.4">
  <img src="https://img.shields.io/badge/Symfony-8-000000?logo=symfony&logoColor=white" alt="Symfony 8">
  <img src="https://img.shields.io/badge/FrankenPHP-1.3-orange" alt="FrankenPHP 1.3">
  <img src="https://img.shields.io/badge/SQLite-zero--config-003B57?logo=sqlite&logoColor=white" alt="SQLite">
</p>

<p align="center">
  <a href="#features">Features</a> ·
  <a href="#quick-start">Quick start</a> ·
  <a href="#configuration">Configuration</a> ·
  <a href="#upgrade">Upgrade</a> ·
  <a href="#whats-next">What's next</a> ·
  <a href="#support-and-community">Support</a> ·
  <a href="#license">License</a> ·
  <a href="#note-on-ai-usage">AI</a>
</p>

---

<p align="center">
  <img src="docs/screenshots/showcase.gif" alt="Prismarr showcase" width="100%">
</p>

<details>
<summary><strong>Static screenshots</strong> (click to expand)</summary>
<br>

<p align="center">
  <img src="docs/screenshots/dashboard.png" width="49%" alt="Dashboard">
  <img src="docs/screenshots/discover.png" width="49%" alt="Search">
</p>
<p align="center">
  <img src="docs/screenshots/calendar.png" width="49%" alt="Calendar">
  <img src="docs/screenshots/radarr.png" width="49%" alt="Movies (Radarr)">
</p>
<p align="center">
  <img src="docs/screenshots/series-detail.png" width="49%" alt="Series detail (Sonarr)">
  <img src="docs/screenshots/downloads.png" width="49%" alt="Downloads (qBittorrent)">
</p>
<p align="center">
  <img src="docs/screenshots/settings.png" width="49%" alt="Settings (custom theme)">
</p>

</details>

---

## About

**Prismarr** brings Radarr, Sonarr, Prowlarr, Seerr, your download
clients and TMDb together in a single modern Symfony interface. No more
juggling tabs to manage your library.

It's not a replacement for Radarr or Sonarr - those run side by side and
keep doing what they do best. Prismarr is the unified control surface:
one search bar that hits the local library and TMDb, one calendar that
merges movie releases and episode airs, one dashboard that surfaces what
matters today (a recent download, a pending request, a trending pick),
and one settings page where every API key lives - never on disk in plain
text and never in environment variables.

The whole thing ships as a single Docker container with SQLite inside.
First boot asks for a language and an admin account, then drops you on the
Services settings to plug your services in. No external database, no Redis,
no per-service `.env` files. Pull the image, mount one volume, you're up.

---

## Project status

Prismarr is maintained by a single developer (for now) in spare time.
The codebase is production-ready - I run it on my own homelab daily - but
support, bug fixes and new features land when I have the bandwidth. There
is no SLA, no commercial backing and no team behind this.

That said, I actively welcome and encourage feedback. **Feature requests,
bug reports, code reviews, UI critiques, design ideas, translations** - if
you take the time to write something, I'll take the time to read it
carefully and reply. Open an issue, drop a PR, or just tell me what's
missing or what could be better. Outside contributors are exactly how a
solo project becomes a real one, and I'd love that to happen.

The [CHANGELOG](CHANGELOG.md) is kept up to date, and the [public Kanban](https://github.com/users/Shoshuo/projects/4)
shows what's in progress, what's planned for the next release and what's
queued for later.

---

## Features

- **Movies & Series:** Radarr and Sonarr libraries with five view modes, **multiple instances side by side** (1080p / 4K / Anime, each first-class in the UI), global `Ctrl+K` search and a quick-add modal with a per-instance target picker.
- **Unified calendar:** movie and episode releases merged across instances, deduped by `tmdbId` / `tvdbId`, with month / week / day views and iCal export.
- **Dashboard:** hero spotlight, upcoming releases, pending Seerr requests, live service health, watchlist, trending and latest additions. Paints instantly, each widget hydrates on its own.
- **Downloads:** full qBittorrent dashboard (server-side pagination, sorting, filters, drag-and-drop upload), Deluge and Transmission pages, and dedicated SABnzbd and NZBGet pages, plus an optional Transmission dashboard widget. Optional Gluetun integration.
- **Search:** one box for movies, series and people, typo-tolerant with a Google-style "did you mean", inline filters (type, genre, rating, sort, hide what you have), a large best-match card and each result's library status. With the box empty: trending movie and series banners, recommendations from your library, trending rows, plus the watchlist and an explorer.
- **VPN status:** With Gluetun, the qBittorrent card shows connection status. Click the blurred address or eye icon to show or hide your public IP.
- **Plex activity (Tautulli):** optional read-only page (now playing, watch stats, graphs, history) plus a "Current Plex activity" dashboard widget. The API key stays server-side and responses are sanitised.
- **Subtitles (Bazarr):** optional admin-only page with Wanted / Movies / Series / History views, plus a per-title subtitle badge on the Films and Series pages, in the quick-look modal and in `Ctrl+K` results — click a badge to search and download a subtitle without leaving Prismarr. Refreshes happen off the request path, so the badges cost nothing to render.
- **Tracearr:** optional read-only page for Plex / Jellyfin / Emby activity (now playing, overview stats, graphs, history, users) via Tracearr's public API. The API key stays server-side and responses are sanitised.
- **Emby activity:** optional "Current Emby activity" dashboard widget read straight from Emby Server's Sessions API (no Tautulli-style add-on needed). Same read-only, server-side-key, sanitised-payload rules as the Plex widget.
- **Theming:** a full instance theme chosen in `/admin/settings → Display` from a catalogue of glance-style presets (HSL colour model resolved to CSS variables server-side, light and dark). The default reproduces the previous dark look exactly.
- **Preferences:** accent colour, UI density, timezone, date format, English / French / Italian UI and TMDb metadata language, settings export / import (credentials always stripped).
- **Security:** Symfony auth with login rate-limiter, non-root container, dynamic CSP, SSRF protection on user-provided URLs, CSRF on every mutation.

---

## Quick start

### Requirements

- Docker and Docker Compose
- At least one of: Radarr, Sonarr, Prowlarr, Seerr, or a download client
  (qBittorrent, Deluge, Transmission, SABnzbd, NZBGet)
- Optional: Gluetun if qBittorrent runs behind a VPN
- Optional: Tautulli, Tracearr or Emby for playback activity, Bazarr for subtitles
- Optional: a TMDb API key (free) to enable the Search page

### Install

**Step 1.** Get a `docker-compose.yml` file. Pick one of the two options below.

#### Option A — Copy-paste

Create a file named `docker-compose.yml` with the following content:

```yaml
services:
  prismarr:
    image: shoshuo/prismarr:latest
    container_name: prismarr
    restart: unless-stopped
    stop_grace_period: 30s
    ports:
      - "7070:7070"
    volumes:
      - prismarr_data:/var/www/html/var/data

volumes:
  prismarr_data:
```

#### Option B — Download

```bash
wget -O docker-compose.yml https://raw.githubusercontent.com/Shoshuo/Prismarr/main/docker-compose.example.yml
```

(or `curl -O https://raw.githubusercontent.com/Shoshuo/Prismarr/main/docker-compose.example.yml && mv docker-compose.example.yml docker-compose.yml`)

#### Option C: Bind-mount (Servarr-style layout)

If you prefer host folders next to your other Servarr containers (Radarr, Sonarr, etc.) for easy browsing, replace the named volume with a bind-mount. The container target must stay at `/var/www/html/var/data`:

```yaml
    volumes:
      - ./prismarr-config:/var/www/html/var/data
```

Drop the top-level `volumes:` block from Option A, and create the host folder before first start: `mkdir -p ./prismarr-config`.

> [!warning]
> If you write your own compose instead of using a template above, the container target for the data volume must be `/var/www/html/var/data`. Prismarr does not use the Servarr `/config` or `/app/config` convention. A bind-mount on the wrong path silently creates an anonymous volume that resets on every redeploy, with no error in the logs.

> [!warning]
> **Unraid:** map the data volume to a dedicated subfolder on your **cache pool** (`/mnt/cache/appdata/prismarr`), not to `/mnt/user/...`. The `/mnt/user` share goes through FUSE (shfs), where Prismarr's session and database I/O can saturate the share and, in the worst case, lock up the whole server. Always point it at a dedicated subfolder (never the `appdata` root) so the container's startup `chown` stays scoped to Prismarr's own data.

---

**Step 2.** Start the container:

```bash
docker compose up -d
```

**Step 3.** Open `http://localhost:7070` in your browser. The setup wizard
asks for the interface language and creates the admin account, then opens
`/admin/settings` on the Services section, where you add TMDb, Radarr,
Sonarr, Prowlarr, Seerr, your download clients and the optional services.
Each card has a Test button.

`APP_SECRET` and `MERCURE_JWT_SECRET` are auto-generated on first boot and
persisted in the `prismarr_data` volume. No `.env` editing required.

### Default port

Prismarr listens on `7070`. To use a different port, change the left side of
the mapping in `docker-compose.yml`:

```yaml
ports:
  - "8080:7070"  # access on http://localhost:8080
```

---

## Configuration

Everything is configured from the UI:

- **First boot**: the setup wizard at `/setup` (language + admin account)
- **Later**: the Settings page at `/admin/settings` (admin only)

External service credentials (TMDb / Radarr / Sonarr / Prowlarr / Seerr
API keys, qBittorrent password, service URLs), display preferences and
language are stored in the SQLite database (`setting` table). They never
appear in environment variables or in any committable file.

Two framework-level secrets - `APP_SECRET` and `MERCURE_JWT_SECRET` - are
auto-generated on first boot and persisted inside the volume at
`var/data/.env.local`. They never leave the volume; you don't have to set,
rotate or back them up manually.

### NordVPN WireGuard status (optional)

If qBittorrent and an HTTP proxy share the same NordVPN WireGuard tunnel, set this
under the Prismarr service's Compose `environment` and recreate the container.

```yaml
PRISMARR_NORD_WIREGUARD: '{"http://qbittorrent:8080":{"interface":"wg0","proxy":"http://qbittorrent:8118"}}'
```

Use the qBittorrent URL from Settings without a trailing slash, its bound interface
and a trusted HTTP proxy on that tunnel. Each URL can have its own entry.
Gluetun takes priority, even when unreachable. Unlisted clients make no Nord requests.

On page load and every 30 seconds while open, Prismarr checks the interface and
queries Nord's IP insights endpoint through the proxy. Connected means the binding
matches and Nord reports a protected proxy exit. This does not test the WireGuard
handshake or the kill switch. An interface mismatch or unprotected exit shows
Disconnected. An inconclusive check shows Unverified.

### Environment variables (optional)

| Variable | Default | Purpose |
|---|---|---|
| `APP_ENV` | `prod` | Switch to `dev` for local development only |
| `PRISMARR_PORT` | `7070` | Internal listening port |
| `TRUSTED_PROXIES` | `127.0.0.1,REMOTE_ADDR` | Peers whose `X-Forwarded-*` headers are believed. `REMOTE_ADDR` means "whichever peer connects directly", re-resolved on every request (also in worker mode), so a proxy / cloudflared on the Docker network works out of the box. It also means a client that can reach the port **directly** may forward a fake IP or scheme for itself (login throttling keys on that IP) — when the port is reachable from untrusted networks, pin the value to your proxy's address or CIDR (e.g. `172.18.0.0/16`) or `PRIVATE_SUBNETS` |
| `DEFAULT_URI` | `http://localhost:7070` | Base URL used when a link has to be generated outside a request (CLI commands, Messenger workers) |
| `DATABASE_URL` | `sqlite:///%kernel.project_dir%/var/data/prismarr.db` | Doctrine DSN — SQLite inside the data volume by default |
| `MESSENGER_TRANSPORT_DSN` | `doctrine://default` | Queue transport for the background refreshes (library, Bazarr, search vocabulary) |
| `MERCURE_URL` / `MERCURE_PUBLIC_URL` | `http://localhost:7070/.well-known/mercure` | Internal and browser-facing URLs of the embedded Mercure hub; point the public one at your external origin behind a proxy |
| `MERCURE_JWT_SECRET` | _(generated)_ | Hub signing secret — auto-generated on first boot into `.env.local`; 32+ characters if you set it yourself |
| `TZ` | `UTC` | Container time zone (e.g. `Europe/Paris`, `Pacific/Honolulu`). Drives both the OS clock and the PHP date helpers — see issue [#12](https://github.com/Shoshuo/Prismarr/issues/12) |
| `PHP_MEMORY_LIMIT` | `1024M` | PHP memory ceiling per request. Bump (e.g. `2048M`, `-1` for unlimited) if you have a very large Radarr / Sonarr library — see issue [#13](https://github.com/Shoshuo/Prismarr/issues/13) |
| `PHP_MAX_EXECUTION_TIME` | `120` | PHP wall-time ceiling per request, in seconds. Bump alongside `PHP_MEMORY_LIMIT` if the films / series page times out |
| `PRISMARR_WORKER` | _(unset)_ | Enables FrankenPHP/Symfony **worker mode** — the kernel is booted once and kept resident, skipping the per-request bootstrap for faster responses. Set to `1` (or `true`) for the default worker count, or to a number (e.g. `4`) to run that many workers. Off by default / `0` / `false` = classic per-request mode; no image rebuild needed to toggle |
| `PRISMARR_WORKER_NUM` | _(2× CPU)_ | Optional explicit worker-thread count; overrides the count when `PRISMARR_WORKER` is enabled. Leave unset to use FrankenPHP's default (2× the available CPUs) |

### Persistent data

Everything lives in the `prismarr_data` Docker volume:

- `prismarr.db` (SQLite database)
- `.env.local` (auto-generated secrets)
- `sessions/` (login sessions)
- `cache/` (TMDb / cover thumbnails)
- `avatars/` (uploaded user avatars)

A standard backup is `docker run --rm -v prismarr_data:/data -v $(pwd):/backup alpine tar czf /backup/prismarr-data.tgz -C /data .`.

### Reverse proxy

Prismarr handles HSTS and Permissions-Policy headers itself. When sitting
behind a reverse proxy that terminates TLS (Traefik, nginx, Caddy,
Cloudflare Tunnel), set `TRUSTED_PROXIES` to your proxy network so that
Symfony reads the right `X-Forwarded-*` headers.

---

## Upgrade

```bash
docker compose pull
docker compose up -d
```

SQLite migrations run automatically on container start. The `prismarr_data`
volume is preserved.

To pin a specific version instead of `latest`:

```yaml
services:
  prismarr:
    image: shoshuo/prismarr:1.0.0
```

### Testing pre-release builds

`shoshuo/prismarr:beta` is the unreleased work-in-progress build of `main`.

> ### /!\ No stability guarantee /!\
>
> **`:beta` can be broken, regress features, or lose data.** It is not held to
> the quality bar of `:latest`, and there is no promise it works as well, or at
> all. **Do not run it on an instance you care about.**

You only ever get `:beta` if you explicitly set `image: shoshuo/prismarr:beta`
in your compose file. The `:beta` tag is built separately and never touches
`:latest`, so users on `:latest` (including with Watchtower or other auto-pull
setups) stay on stable. If you *do* opt into `:beta`, auto-pull will keep
fetching fresh pre-release builds, which is usually what a tester wants.

If you still want to help test it:

- Back up your `prismarr_data` volume before switching, and again before each
  `:beta` pull. A pre-release database migration may not be safely reversible,
  so going back to `:latest` can require restoring that backup.
- Report problems on the issue tracker with a `[beta]` prefix in the title,
  including the version shown on **Settings → Updates** and `docker logs prismarr`.

---

## What's next

Everything lives on the [public Kanban](https://github.com/users/Shoshuo/projects/4): what's in progress, what's planned for the next release, and what's parked for later.

---

## Support and community

Prismarr is built by one person in spare time. Two ways to be part of it:

- **Join the [Discord](https://discord.gg/wd4hwU3jTF)** to ask for help, report
  issues, share setups, or follow what's coming next.
- **[Buy me a coffee](https://buymeacoffee.com/shoshuo)** if Prismarr is useful
  to you and you'd like to support the time that goes into it. Entirely
  optional, and every bit is appreciated.

For anything that needs tracking (bugs, feature requests), GitHub issues and
pull requests stay the right place. See [Contributing](#contributing).

---

## Tech stack

- **Backend**: PHP 8.4 / Symfony 8 / Doctrine ORM
- **Server**: FrankenPHP (Caddy + PHP embed, worker mode) supervised by s6-overlay
- **Frontend**: Tabler UI + Alpine.js + Turbo (Hotwire) via Symfony AssetMapper
- **Database**: SQLite (zero-config, automatic Doctrine migrations)
- **Cache + sessions**: filesystem (no Redis required)
- **Queue**: Symfony Messenger (Doctrine transport)
- **Real-time**: Mercure SSE built into Caddy

A single Docker container ships everything. The image is `~282 MB` and runs
on `amd64` and `arm64`.

---

## FAQ

**Why PHP / Symfony?**
Because the developer (me) is comfortable with it and Symfony 8 lets a
solo dev ship a polished, testable, batteries-included web app fast.
The runtime is FrankenPHP in worker mode, so the per-request overhead
is small. Performance is a non-issue at homelab scale.

**ARM / Raspberry Pi support?**
Yes. The image is built for `linux/amd64` and `linux/arm64`. It runs
on a Raspberry Pi 4/5, an Apple Silicon Mac, or any arm64 NAS.

**Does Prismarr need internet access?**
Only for TMDb (cover art, metadata, search) and the Servarr
services you point it at. The app itself works fully on a LAN; if
you don't configure TMDb, the Search page is the only feature
that goes dark.

**Can I run it behind a reverse proxy?**
Yes. Set `TRUSTED_PROXIES` to your proxy network (see Configuration).
HSTS and Permissions-Policy headers are emitted by the embedded
Caddy.

**Where are my API keys stored? Is it safe?**
In the SQLite database (table `setting`). The database lives in the
`prismarr_data` Docker volume, never in environment variables, never
in any file under version control. The export feature strips every
key matching `api_key`, `password` or `secret` so accidentally
sharing your config is safe.

**How do I back up my install?**
Snapshot the `prismarr_data` Docker volume (one-liner in the
Configuration section). It contains the SQLite DB, the auto-generated
secrets, sessions, cache and avatars - everything needed to restore.

**Can I contribute a translation in another language?**
Yes - duplicate `symfony/translations/messages+intl-icu.en.yaml` to
your locale (e.g. `messages+intl-icu.de.yaml`), translate, and open
a PR. Also add the locale to `LocaleSubscriber::SUPPORTED`,
`framework.enabled_locales` in `symfony/config/packages/translation.yaml`,
and the interface language options in `AdminSettingsController` and
`symfony/templates/admin/settings.html.twig`. Add its language-name keys
to the translation catalogs. The setup wizard uses the supported locale list.

---

## Contributing

Contributions are welcome - please open an issue first to discuss the scope
before submitting a PR.

- **Contributor guide**: [CONTRIBUTING.md](CONTRIBUTING.md) (Definition of Done + golden rules)
- **Code of conduct**: [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md) (Contributor Covenant 2.1)
- **Security vulnerability**: [SECURITY.md](SECURITY.md) - please **do not** open a public issue, contact by email
- **Changelog**: [CHANGELOG.md](CHANGELOG.md)

Before any commit: `make check` (PHP lint + Twig lint + full PHPUnit suite).

---

## License

[AGPL-3.0](LICENSE) - you may use, modify and redistribute Prismarr freely,
including in self-hosted production. Derivatives must remain open source
under the same license.

---

## Acknowledgements

Inspired by the remarkable work of:

- [Overseerr / Seerr](https://github.com/Fallenbagel/jellyseerr)
- The [Servarr](https://wiki.servarr.com/) family (Radarr, Sonarr, Prowlarr, Bazarr…)
- [Tabler](https://tabler.io/) for the UI kit

And, on a more personal note: thank you to my friends and family for the
patience, the encouragement, and for asking "so when does it ship?" often
enough to keep me going. This release is for you.

---

## Star history

[![Star history](https://star-history.dera.page/svg?repos=Shoshuo/Prismarr&type=Date)](https://star-history.dera.page/#Shoshuo/Prismarr&Date)

---

> ## Note on AI usage
>
> Prismarr is a solo project. I make the calls on what to ship, what to drop, how things plug together. The bugs are on me too. [Claude Code](https://claude.com/claude-code) (Anthropic) helped me move faster on the chunks listed below; the rest is mine.
>
> To stay transparent, here are the concrete areas where it was actively helpful:
>
> **Primary uses**
>
> - **i18n translation and key wiring** - English isn't my native language; Claude handled the bulk of the EN/FR YAML files (4 188 keys on each side, kept in exact parity) and the `trans()` call sites in PHP and Twig.
> - **Log and JavaScript debugging** - faster triage of stack traces, Turbo/Alpine quirks, and front-end edge cases I couldn't reproduce locally.
> - **API endpoint cataloguing** - mapping the ~600 endpoints across Radarr v3, Sonarr v3, Prowlarr v1, Seerr, qBittorrent v2 and TMDb v3 from their OpenAPI specs.
> - **Code audits** - flagging missed translations, forgotten edge cases and bugs in my own code.
> - **SVG icons and illustrations** - generating and tweaking inline SVGs (logo variants, empty-state illustrations, status icons) when no off-the-shelf asset matched.
>
> **Secondary uses**
>
> - **PHPUnit test debugging** - turning failing assertions into readable diffs.
> - **Mobile responsive design** - tightening the calendar week/day views, sidebar collapse and dashboard widget grids on phones.
> - **Security review and hardening** - second-opinion checks on SSRF guards, CSP, CSRF tokens, XSS, SQL/XML injection patterns, profiler exposure.
> - **Documentation translation and polish** - README, CHANGELOG, CONTRIBUTING, SECURITY, CODE_OF_CONDUCT in both English and French.
> - **Local commit messages and the private PROGRESSION.md log** - keeping the per-session journal readable. That file lives only on my machine and is never pushed to GitHub.
> - **Single-container Docker design** - the FrankenPHP + s6-overlay layout that supervises the web server and the messenger worker.
>
> Nothing landed without me reading it, running it, and watching `make check` go green (PHP lint + Twig lint + full PHPUnit). Claude is a tool I leaned on, not a co-author.

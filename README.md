# AI Share Gallery (`ai-static-sites`)

[![PHPUnit CI](https://github.com/liulinke/ai-share-gallery/actions/workflows/ci.yml/badge.svg)](https://github.com/liulinke/ai-share-gallery/actions/workflows/ci.yml)
[![License: GPL v2+](https://img.shields.io/badge/License-GPL_v2%2B-blue.svg)](./LICENSE)

[中文文档](./README.zh-CN.md) | English

A self-hosted WordPress plugin & full deployment kit for **publishing, showcasing, and managing AI-generated static web pages** (single `.html`, `.zip`, or an entire project folder) on an **isolated preview subdomain**.

Built for creators who generate interactive pages, mini-games, visualizations, and tools with AI assistants (ChatGPT, Claude, DeepSeek, Doubao, Cursor, etc.) and want a shareable live URL in minutes—without touching servers or risking WordPress admin cookie theft.

---

## Live Deployment (AI 漫游记)

This project powers the live community showcase **「AI 漫游记」**:

- **Public Works Gallery**: https://sites.liulinke.com/
- **Main Portal & Creator Studio**: https://myweb.liulinke.com/
- **Creator Guide**: https://myweb.liulinke.com/support
- **Creator Terms**: https://myweb.liulinke.com/terms
- **Invite-Code Registration & Application**: https://myweb.liulinke.com/register

---

## Why AI Static Sites?

Hosting user-uploaded HTML/JS on the same domain as WordPress exposes administrator cookies to XSS. **AI Static Sites** solves this cleanly:

1. **Strict Dual-Domain Cookie Isolation**: WordPress login and management live on the main host (e.g., `myweb.example.com`), while every uploaded static site, creator directory, and creator profile renders exclusively on a separate preview subdomain (e.g., `sites.example.com`).
2. **Zero-Friction Uploads**: Drag and drop a single `.html` file, a `.zip` archive, or an **entire local folder** (auto-zipped in the browser), or publish directly from an AI coding agent via the REST API (`POST /wp-json/ai-static-sites/v1/sites`) with WordPress Application Passwords.
3. **Stateless Private Previews**: Private works are protected by a two-stage HMAC link token → `HttpOnly` scoped preview cookie (2-hour TTL), with byte-identical 404 responses for private and non-existent sites to prevent existence leaks.
4. **Data / UI Separation**: Both the gallery homepage (`/_aiss/home.json`) and creator profile pages (`/_aiss/profile/{user}.json`) separate structured JSON payloads from single-file HTML templates—shipping with two built-in responsive skins (**Editorial Dark** & **Warm Paper Magazine**) plus custom HTML overrides.

---

## Core Features

- **Creator Experience**
  - Upload single `.html`/`.htm`, `.zip`, or entire project directories with automatic dangerous-file filtering (`.php`, `.sh`, `.exe`, etc. skipped with warnings) and atomic staging swaps.
  - Local custom avatar upload (overrides Gravatar globally), creator cover image, per-site cover image, and creator-selectable profile skin.
  - Simplified Creator Admin mode (hides noisy WordPress Dashboard/Posts/Comments/Tools menus for non-admins) + strict per-author Media Library isolation.
  - Built-in Beta Feedback channel (`内测反馈`) with up to 3 private screenshot attachments and email notifications.
  - Optional Shadow-DOM floating "Back to Creator Profile" pill on standalone works.
- **Operations & Governance**
  - Invite-code self-registration (`/register`), one-code-one-user enforcement, admin batch invite management, and visitor invite-code application form.
  - Mandatory Creator Terms (`/terms`) acceptance on registration & login (with version/timestamp/IP audit trail and returning-user memory).
  - Admin content moderation ("Takedown & Lock" forces a site private and prevents the author from re-publishing) + footer abuse reporting.
  - Per-user quotas (default 20 sites / 500 MB total; admins exempt), IP rate limiting, built-in lightweight SMTP mailer, optional ICP filing display, and lightweight per-site view counts (PV).
- **Performance & Security**
  - Optional Nginx `X-Accel-Redirect` static file delivery after PHP auth gate.
  - Immutable `post_id`-based storage paths so renaming slugs never breaks disk state.
  - Non-destructive plugin uninstall by default (preserves uploaded sites and metadata).

---

## Quick Start (Local Docker Environment)

The repository includes a turnkey Docker Compose environment (WordPress PHP-FPM + MariaDB + Nginx with dual-host routing):

```bash
# 1. Start with seeded demo data (admin/admin + 10 creators with 1–10 sites each + 3 empty creators)
./docker/env.sh seeded

# 2. Or switch to a clean empty environment (admin/admin only)
./docker/env.sh empty

# 3. Check status / stop
./docker/env.sh status
./docker/env.sh down
```

### Run Automated Tests (PHPUnit)

The test suite runs entirely in-memory (no database required) and covers routing, security, upload pipeline, REST API, governance, feedback, home/profile rendering, and end-to-end HTTP flows (85+ tests, 1,000+ assertions):

```bash
phpunit -c phpunit.xml.dist
# or: php /path/to/phpunit.phar -c phpunit.xml.dist
```

---

## Production Deployment

1. Copy the `ai-static-sites/` folder into `wp-content/plugins/` and activate **AI Static Sites**.
2. Configure DNS & Nginx for both your main host and preview subdomain (see [ai-static-sites/docs/nginx.md](./ai-static-sites/docs/nginx.md) and [docs/deployment.md](./docs/deployment.md)).
3. In **Settings → AI Static Sites**, set your **Preview Subdomain**, **Support Email**, **Invite Request Email**, and optional **SMTP** / **X-Accel-Redirect** settings.
4. Set your site title and tagline in **Settings → General** (the tagline automatically renders as the gallery subtitle).

### AI Agent One-Click Publish Skill

See [skills/publish-static-site/SKILL.md](./skills/publish-static-site/SKILL.md) for the companion skill that lets AI assistants package, self-check, and publish static sites directly to your WordPress instance via Application Passwords.

---

## Repository Structure

```text
ai-static-sites/          WordPress plugin source (includes / templates / assets / docs)
docker/                   Local Docker Compose WordPress test env & one-command reset scripts
docs/                     Deployment & backup handbook, ADRs (docs/adr/)
scripts/                  Production deploy, backup & local restore drill scripts
skills/                   Companion AI agent skill for one-click publishing
tests/                    In-memory PHPUnit unit & end-to-end HTTP test suite
```

Architecture Decision Records (ADRs) are documented under [docs/adr/](./docs/adr/), and domain terminology is defined in [GLOSSARY.md](./GLOSSARY.md).

---

## License

Licensed under the [GNU General Public License v2.0 or later](./LICENSE) (`GPL-2.0-or-later`).

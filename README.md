# Church Timer — Advancement

A lightweight web countdown timer and stage notice system with a PIN-protected mobile remote control and flat-file PHP backend.

## Files

- **[timer.html](timer.html)** — Public stage/projector display screen:
  - Polls `state.php` every 2.5 seconds and stays clock-synced using `serverTime`.
  - Enters fullscreen automatically when started locally via **Start timer** or **Quick set** presets.
  - Black stage display with traffic-light colors (**green** > 30%, **yellow** 10–30%, **red** ≤ 10% and expired) and subtle threshold flashes.
  - Hides leading `00:` hours under 1 hour, displays an optional session/speaker label, shows a local wall clock, and acquires a Screen Wake Lock while running.
  - Glowing perimeter light strip running around the timer rectangle (`#timerCard`), shifting traffic-light colors as time runs down and chasing red on expiration.
  - Full-screen **Notice** and **Alert** overlays featuring a circular countdown arc of remaining timer duration.
- **[control.html](control.html)** — PIN-locked remote control UI:
  - Live preview of the on-screen countdown, session label, and status.
  - Start timers (`1–600` min) with presets and optional session/speaker label.
  - Live adjustments while running or paused: **Pause / Resume**, **-1m**, **+1m**, **+5m**, and **Reset**.
  - Send and clear full-screen **Notice** or **Alert** messages with quick presets and optional auto-dismiss (`15s`, `30s`, `60s`, or until cleared).
  - In-app **Change PIN** modal (supports 4–8 character PINs).
- **[state.php](state.php)** — JSON API backend managing `state.json` and `pin.json` with IP-based rate limiting on failed PIN attempts (5 attempts per 5 minutes).
- **[state.json](state.json)** — Current persisted timer and notice state.
- **[.htaccess](.htaccess)** — Blocks direct HTTP access to `*.json` files (`pin.json`, `state.json`) on Apache.

## Setup & Usage

1. Host the folder on any PHP 7.4+ web server (Apache, Nginx, or `php -S`).
2. Open `timer.html` on the stage/display screen.
3. Open `control.html` on a phone, tablet, or media-booth browser.
4. Enter the default PIN (`1234`) and immediately change it using the **PIN** button in the top-right bar.

> **Nginx note:** `.htaccess` only applies to Apache. On Nginx, add a rule blocking direct access to `\.json$` files in this directory so `pin.json` and `state.json` cannot be read directly.

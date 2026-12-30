# OpenELO

> **Asynchronous chess tournaments, open to everyone.**

Anyone creates an account, creates a tournament, registers players and
launches the rounds; **standings and pairings are public**. Games are played
over the board, online on an independent platform, or both.

The flagship format is the **asynchronous dynamic tournament** (system
`dynamic`, "open async Swiss"):

- **monthly rounds**, players agree on date and time
- **entries always open**: newcomers play from the next round
- a player can **sit out a month** without leaving, keeping their results
- **no byes**: with an odd number the last three form a **triangle** and the
  second-last plays two games (11 players: 1-2, 3-4, 5-6, 7-8, 9-10, 10-11)
- standings = **sum of the best 4 results** (configurable)
- the round in progress can be **re-paired** keeping the games already played
- **administrators**: the creator invites them by email; they can manage everything
  except deleting the tournament and appointing other administrators

Swiss system and round robin are still available as alternative systems.

> **Mission history.** Decentralized Elo rating → chess schools (Aug 2026) →
> weekly tournaments (early Dec 2026) → asynchronous dynamic tournaments
> (end of Dec 2026). Nothing has been removed: see `DESIGN.md`.

## Quick Start

```bash
docker compose up -d
php -f migrate.php   # or visit /migrate.php
```

Open http://localhost:8080

## Features

### Asynchronous dynamic tournaments (current mission)

- New system `dynamic`: pairing by neighbours, triangle instead of byes,
  best-N standings (`tournaments.counted_results`), absences per round
  (`tournament_absences`), re-pair of the round in progress
- Defaults for a new tournament: dynamic system, 30 days per round, best 4

### Tournament platform (early December 2026)

- Organizer accounts: sign up, log in, email verification, password reset
- Tournaments: Swiss system or round robin, number of rounds, days per round
  (7 = one round a week), time control, venue, offline / online / hybrid,
  online platform, public or private
- Players: one by one, pasted as a list (`Last First, rating, club`), or
  imported from a school class; withdraw / reinstate keeps the history
- Rounds: launch with one click, deadline = launch date + days per round,
  cancel the last round while it has no results, finish / reopen
- Pairings
  - **Swiss** (Dutch flavour, simplified): score groups, top half vs bottom
    half, no rematches (backtracking), colour balance, bye to the lowest
    ranked player without one. Not FIDE-certified: see roadmap (JaVaFo / bbpPairings)
  - **Round robin**: Berger schedule (circle method), generated round by
    round; games against withdrawn players become forfeits automatically
- Results: 1-0, 0-1, ½-½, forfeits, plus an optional link to the online game
- Standings with tie-breaks: Buchholz Cut 1, Buchholz, Sonneborn-Berger, wins
  (round robin: Sonneborn-Berger, wins) and a round-by-round grid
- Public pages: `?page=explore` (all public tournaments) and
  `?page=tournament&id=N` (standings, pairings, players) — no login needed

Domain logic lives in `src/tournament.php`, view helpers in
`src/tournament_view.php`.

### Legacy products

Both still available, just unlinked from the main navigation.

**Chess school platform (Aug 2026)** — classes, students, enrollments.
Reachable at `?page=home_school`, `?page=dashboard_school`, `?page=classes`,
`?page=students`. Class rosters can be imported into a tournament.

**Rating system (original mission)**

- Decentralized rating system based on trust circuits
- No login/password — everything works via email confirmations
- Double validation for clubs and players, triple validation for match results
- FIDE-style K factor (40/20/10)

Reachable at `?page=home_rating`, `?page=circuits`, `?page=clubs`,
`?page=players`, `?page=matches`, `?page=create`, `?page=submit`.

## API

JSON API for scripts and other apps: `?page=api_v1&action=<action>`.

- **Personal keys**: created in *Account → API access*; shown **once** at
  creation (only a SHA-256 hash is stored), revocable at any time.
- **Per-user switch**: the API is off by default; a user with the API off
  cannot operate through it, whatever keys they hold.
- Auth header: **`X-Api-Key: oe_...`** (works everywhere). `Authorization: Bearer oe_...`
  also works, but some shared hostings (including openelo.org) strip it.
- The API acts with the user's permissions (creator / administrator).

| Action | Method | Params |
|---|---|---|
| `me` | GET | |
| `tournaments` | GET | `archived=1` for the archive |
| `tournament`, `standings`, `admins` | GET | `id` |
| `pairings` | GET | `id`, `round` (default: last) |
| `tournament_create` | POST | name, system, mode, online_platform, location, time_control, description, round_days, rounds_planned, counted_results, start_date, is_public |
| `tournament_update` | POST | `id` + any field above (partial) |
| `tournament_finish`, `tournament_reopen` | POST | `id` |
| `tournament_delete` | POST | `id` (creator only): 1st call → archive, on an archived tournament → deleted (always soft) |
| `tournament_restore` | POST | `id` (creator only): back from the archive |
| `players_add` | POST | `id`, `players: [{first_name, last_name, rating, club, online_handle, email}]` |
| `player_update`, `player_remove`, `player_reinstate` | POST | `id`, `player_id` (+ fields) |
| `absence_set` | POST | `id`, `player_id`, `absent`, `round` (default: next) |
| `round_launch`, `round_cancel` | POST | `id` |
| `round_regenerate` | POST | `id`: rebuilds the open round with the current present/absent players, keeping as much as possible |
| `round_repair` | POST | `id`, `absent: [player_id...]` |
| `results_set` | POST | `id`, `results: [{pairing_id, result}]` |
| `admin_invite`, `admin_revoke` | POST | `id`, `email` / `admin_id` (creator only) |

```bash
curl -H "X-Api-Key: $OPENELO_API_KEY" "$OPENELO_API_URL/?page=api_v1&action=tournaments"
curl -X POST -H "X-Api-Key: $OPENELO_API_KEY" -H "Content-Type: application/json" \
     -d '{"name":"Open 2027","system":"dynamic"}' "$OPENELO_API_URL/?page=api_v1&action=tournament_create"
```

## Configuration

Copy `.env.example` to `.env` and configure:

- `BASE_URL` - Your app URL
- `SMTP_*` - Email settings for production
- `CONTACT_MAIL_ENABLED` - Set to `1` to send contact form emails (default `0`: messages are only logged to `data/emails`)
- `FORCE_LANG` - Pin the UI to one language (default `it`; set to empty to re-enable the language switcher)
- `DEFAULT_LANG` - Default language when `FORCE_LANG` is empty (en/it)
- `DB_TYPE` - Database type: `sqlite` (default) or `mysql`
- `DB_*` - Database connection settings (for MySQL)

### Language

The UI is fully bilingual (IT/EN), but we ship in **Italian only** for now:
`FORCE_LANG=it` pins the language at code level and hides the language switcher.
All English translations are kept in `src/lang.php` and come back the moment
`FORCE_LANG` is emptied.

### Look & feel

The interface is inspired by ChessKid: light, colourful, very rounded, with
chunky buttons. All of it lives in `public/style.css` — the design tokens sit
in `:root` (the previous dark palette is kept there, commented out) and a
final section shapes the components. Headings use **Nunito** from Google Fonts
with a system fallback, so the site still looks right if the font cannot load.

### Legacy Hosting Support

For hosting that doesn't support environment variables:

1. Copy `env.php.example` to `env.php`
2. Fill in your configuration values
3. The app will automatically load it

## Database Migrations

Run database migrations to set up or update the schema:

```bash
# From command line
php -f migrate.php

# Or visit in browser (legacy hosting)
https://yourdomain.com/migrate.php
```

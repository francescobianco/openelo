# OpenELO

> **Chess tournaments, one round a week.**

Tournament management and tournament direction system: anyone creates an
account, creates tournaments, registers players and launches the rounds.
**Standings and pairings are public**. Games are played over the board,
online on an independent platform (Lichess, Chess.com, ...), or both:
OpenELO never hosts the games, it directs the tournament.

The flagship format is the **asynchronous tournament**: one round per week,
each round with its own deadline.

> **Mission change (December 2026).** OpenELO was first a decentralized Elo
> rating system, then (August 2026) a platform for chess courses and schools.
> Both products are **still in the repository and still working**
> (see [Legacy](#legacy-products)), they are simply no longer the main entry
> point. See `DESIGN.md`.

## Quick Start

```bash
docker compose up -d
php -f migrate.php   # or visit /migrate.php
```

Open http://localhost:8080

## Features

### Tournament platform (current mission)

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

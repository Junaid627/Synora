# Synora

**Free video calls, chat and live Urdu translation, in your browser.**

Synora is a web communication platform with chat, HD audio and video calls, and a built-in AI assistant. Its main feature is **live translated captions**: during a call, each person's speech is recognised, translated into the listener's language (Urdu, Roman Urdu, English, Arabic or Chinese) and shown as captions in about a second. An AI voice can also read the translation aloud.

- **Live demo:** https://synora.gt.tc
- **Author:** Junaid Nasir (BSCS-087), BS Computer Science, The University of Faisalabad
- **Course:** Web Technologies, semester project

![Live translated captions](docs/screenshots/20-call-captions.png)

## Screenshots

| Dashboard | Chat | AI assistant |
|---|---|---|
| ![](docs/screenshots/03-dashboard.png) | ![](docs/screenshots/04-chat.png) | ![](docs/screenshots/08-ai-translate.png) |

| Sign in | Admin panel | Mobile |
|---|---|---|
| ![](docs/screenshots/01-login.png) | ![](docs/screenshots/13-admin-overview.png) | ![](docs/screenshots/m03-chat.png) |

## Features

- Sign up and sign in, password reset, session management.
- Contacts: search, requests, accept or reject, block.
- Direct and group chats with reactions, edits, read receipts, typing status, file sharing and voice messages.
- 1-to-1 audio and video calls (WebRTC) with mute, camera toggle and screen sharing.
- **Live translated captions** in calls (Whisper speech recognition plus GPT-OSS translation), with an optional AI voice.
- AI assistant: chat, translate (understands Roman Urdu), rewrite, write emails and summarise chats.
- Admin panel: statistics, users and roles, reports, platform settings, audit log and a security checklist.
- Dark and light themes, responsive layout for phones, right-to-left text for Urdu and Arabic.

## Tech stack

| Layer | Technology |
|---|---|
| Frontend | HTML5, CSS3, JavaScript (ES modules), Bootstrap 5.3, Bootstrap Icons |
| Real-time | WebRTC (peer-to-peer media and data channel), Web Audio API |
| Backend | PHP 8.2+ (small custom framework: router, validator, PDO) |
| Database | MySQL / MariaDB (23 tables) |
| AI | Groq API: `openai/gpt-oss-120b` (chat and translation), `whisper-large-v3-turbo` (speech to text) |
| Hosting | InfinityFree (Apache, PHP, MySQL, free SSL) |

## Folder structure

```
Synora/
├── frontend/            public web root
│   ├── index.php        single-page app entry
│   ├── api/v1/index.php REST API front controller (83 routes)
│   └── assets/          js/ (app, call, live captions, views), css/, img/
├── backend/             private, never served directly
│   ├── app/             Controllers/ and Services/
│   ├── core/            Router, Database, Auth, Csrf, Validator, RateLimiter…
│   ├── config/          config.php, routes.php, database.php
│   ├── database/        schema.sql, seeds/, migrations/, install.php
│   ├── storage/         uploads, logs, sessions
│   └── views/app.php    HTML shell and security headers
├── tests/               JS, PHP and end-to-end tests
├── docs/                documentation and screenshots
├── .env.example  .gitignore  .htaccess  LICENSE
```

## Installation (local)

Requirements: PHP 8.2+ with `pdo_mysql`, `mbstring`, `fileinfo` and `curl`; MySQL or MariaDB.

1. Copy the environment file and fill in your database details and Groq key:
   ```bash
   cp .env.example backend/.env
   ```
   Get a free Groq key at https://console.groq.com/keys and set `GROQ_API_KEY`.
2. Create the database, tables and the first admin account:
   ```bash
   php backend/database/install.php --admin-email=you@example.com --admin-user=admin --admin-pass=YourStrongPass123
   ```
3. Start the development server:
   ```bash
   php -S 127.0.0.1:8080 -t frontend frontend/dev-router.php
   ```
4. Open http://127.0.0.1:8080 in Chrome or Edge and sign in.

## Deployment (shared hosting such as InfinityFree)

1. Upload the whole folder into `htdocs/`. The root `.htaccess` serves `frontend/` and blocks `backend/`.
2. Create a MySQL database in the control panel and import `backend/database/schema.sql` and `backend/database/seeds/seed.sql` in phpMyAdmin.
3. Put your settings in `backend/.env`. If the file manager cannot edit dotfiles, put `DB_PASS=` and `GROQ_API_KEY=` lines in `backend/config/secrets.txt` instead; it is loaded after `.env` and is blocked from the web.
4. Register an account, then set its `role` to `admin` in the `users` table.

## Security

CSRF tokens on every write, same-origin check, bcrypt password hashing and a password policy, rate limits and login lock-out, session revocation, Content-Security-Policy with a nonce, and uploads stored outside the web root.

## License

MIT. See [LICENSE](LICENSE).

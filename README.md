# Learning OS

Learning OS is the Laravel backend for [ConvoLab](https://convo-lab.com/) and Currio. It handles identity, Japanese writing practice, card scheduling, audio generation, and cross-device sync.

## How it works

```mermaid
flowchart LR
  Web["ConvoLab web"] --> API["Laravel API"]
  Mobile["iOS and Android"] --> API
  Chrome["Chrome extension"] --> API
  API --> Domains["Journal · Study · Media · Sync"]
  Domains --> DB[(PostgreSQL)]
  Domains --> Jobs["Queue workers"]
  Jobs --> Media["Object storage"]
  Jobs --> Generation["Language and speech providers"]
```

Three problems shaped the design.

- **What happens when a learner reviews cards offline?** A [prepared session](docs/rotating-cloze-offline.md) freezes the material and scheduling state. Receipts let clients retry individual events after reconnecting without counting a review twice.
- **How do different devices agree on the next review?** [Shared scheduling examples](docs/fsrs-golden-fixture.md) fix the inputs, timestamps, and expected outputs for the same FSRS profile.
- **What if the server saves an edit but the response gets lost?** [Journal sync tests](tests/Feature/Journal/JournalCrossClientSyncTest.php) cover retries, stale edits, and deleted entries. The [shared API fixtures](docs/compatibility-wire-fixtures.md) let clients check their decoders against server output.

[Architecture](docs/architecture.md) · [Web client](https://github.com/andyroo2000/convo-lab) · [iOS](https://github.com/andyroo2000/convo-lab-ios) · [Android](https://github.com/andyroo2000/convo-lab-android)

## Requirements

- PHP 8.3 or newer (CI and deployment currently use PHP 8.5)
- PHP ZIP extension and PDO SQLite for local setup
- Composer 2
- Node.js 24
- npm 11

## Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm install
```

## Development

```bash
composer run dev
```

### Connect the ConvoLab web client

For API work, run `php artisan serve --host=127.0.0.1 --port=8000` and `php artisan queue:listen` in separate terminals instead of the combined development script. This leaves the Vite port free for the client. In the web checkout, run `npm ci` and then `LEARNING_OS_API_URL=http://127.0.0.1:8000 npm run dev`. The client proxies same-origin requests to this address. Generation and cloud media require their respective provider configuration.

## Verification

```bash
composer run lint
composer run test
npm run build
```

## Architecture Direction

See [docs/architecture.md](docs/architecture.md) for the current platform architecture notes.

- Keep controllers focused on HTTP concerns.
- Put business operations in actions or services.
- Keep persistence in models and migrations.
- Use policies for authorization.
- Use resources or transformers for API response shape.
- Build shared flashcard, review, media, and sync behavior in explicit domains as the need appears.
- Keep ConvoLab and Currio product-specific behavior out of shared domains unless the sharing pressure is real.

## ConvoLab study compatibility

- `POST /api/study/offline-reserve` returns the authenticated user's scheduled cards due
  within five days plus five days of their configured new-card target.
- `GET /api/study/cards/{cardId}` returns a canonical card by server or client-generated
  identifier for incremental client sync.
- Daily Audio produces drill, dialogue, and story tracks. Provider failures fall back to
  deterministic card-based scripts so a practice remains usable.
- Manual card drafts receive generated reading, meaning, and media
  enrichment without overwriting concurrent user edits.
- Content generation has no monthly entitlement or cooldown quota. Short-window endpoint
  rate limits remain as operational abuse protection.

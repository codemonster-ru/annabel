# Changelog

All significant changes to this project will be documented in this file.

## [2.2.0] - 2026-11-29

- Report failed session reads, writes and deletions. Publish a rotated session
  cookie after persisting the replacement record. Explicit invalidation removes
  the old record independently of custom rotation overrides.
- Re-encrypt session payloads read with a previous key and report unreadable
  payloads via `UnreadableSession`, a `RuntimeException` subtype.
- Preserve atomic file replacement when a write or rename fails and treat
  concurrent deletion of an already removed file as successful.

## [2.1.0] - 2026-11-27

### Changed

- Added PSR-20 clock injection for deterministic TTL, cookie, and file-GC expiration.

### Fixed

- Isolated Redis test doubles from native extension classes so Psalm can analyse them without suppressions.

## [2.0.1] - 2026-06-10

### Fixed

- Added the session invalidation API promised by `2.0.0`, including data clearing, ID rotation, and destruction of the old session.

## [2.0.0] - 2025-12-28

### Added

- Payload encryption (libsodium), key rotation, and plaintext auto-migration.
- TTL support: putWithTtl, ttl, expiresAt, touch, touchAll, sweepExpired.
- Namespaced sessions, SessionScope, and SessionManager (non-static API).
- New handlers: Redis, Redis Cluster, Redis Sentinel, Predis, PSR-16 Cache.
- Retry/backoff for Redis/Predis/Cache handlers.
- Helpers: keysMatch, dump redaction, size, count, and debug tools.
- CI: PHP matrix on Linux/Windows/macOS, static analysis, coverage, Redis integration, stress tests.
- Docs: security policy, checklist, migration guide, production configs.

### Fixed

- Session ID validation and fixation protection.
- Session destroy no longer starts a new session and clears cookie by default.
- File handler locking and mkdir failure handling.
- JSON encode/decode errors now surface as exceptions.

### Changed

- ArraySessionHandler now stores raw payload strings.
- Cookie defaults auto-detect HTTPS and enforce secure for SameSite=None.

## [1.1.0] - 2025-11-16

### Added

- Implemented support for user session ID via the SESSION_ID cookie.
- Added automatic setting of the cookie at session start.
- The session system now stores the ID between requests.

### Fixed

- Fixed a critical bug where each session was re-created on each request.
- Fixed desynchronized behavior between Session::start() and session().
- Fixed incorrect Store behavior where session data was never saved or re-read.

### Changed

- Updated Store::__construct() logic - the session ID is now read from the cookie.
- Store::start() logic now sets the session cookie on first run.
- Session::store() no longer creates a new Store each time and works reliably.

## [1.0.0] - 2025-10-24

### Added

- Session facade - simple static API to manage sessions in any PHP project:
  - Session::start() - initializes a session with file or array handler.
  - Session::get(), Session::put(), Session::forget(), Session::all(), Session::destroy().
- Store class - encapsulates individual session state and serialization logic (JSON-based).
- Session handlers:
  - FileSessionHandler - stores session data as JSON files.
  - ArraySessionHandler - in-memory session handler, useful for CLI or testing.
  - Full compatibility with native PHP SessionHandlerInterface.
- Custom handler support - pass any handler implementing SessionHandlerInterface.

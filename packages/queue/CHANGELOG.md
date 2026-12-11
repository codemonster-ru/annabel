# Changelog

## [2.0.0] - 2026-12-12

- Breaking: SQL jobs use reservation identity for settlement. A duplicated or stale handle may no longer acknowledge or release a job.
- Add reservation_token to each live SQL jobs table before starting Queue 2.0 workers. Stop old workers and writers during migration and avoid mixed-version traffic.
- Move active jobs to failed storage atomically in the supported SQL profiles.

## [1.1.0] - 2026-11-27

- Added optional PSR-20 clock injection for deterministic queue timestamps.

## [1.0.0] - 2026-06-10

- Added queue contracts.
- Added sync queue driver.
- Added Redis queue driver and Redis failed job repository.
- Added queue manager and job result value object.

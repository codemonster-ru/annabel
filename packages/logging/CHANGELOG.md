# Changelog

## [2.0.0] - 2026-12-12

- Breaking for 2.0: FileLogger renders context objects by class without invoking
  object conversion callbacks, and interpolates scalar and null context only.
- Normalize nested context safely and preserve the reserved exception diagnostic
  map. See the [upgrade notes](README.md#upgrade-to-20) for migration details.

## [1.1.0] - 2026-11-27

- Added optional PSR-20 clock injection for deterministic log timestamps.

## [1.0.0] - 2026-06-10

- Added PSR-3 file logger.
- Added logger channel manager.

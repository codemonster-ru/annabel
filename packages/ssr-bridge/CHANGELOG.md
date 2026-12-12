# Changelog

All notable changes to this project will be documented in this file.

## [3.0.0] - 2026-12-12

- Breaking: HTTP mode requires an explicit trusted HTTP or HTTPS renderer endpoint and does not follow redirects.
- Local rendering enforces configurable time, input and output limits and reports bounded failures without partial HTML.
- Use the packaged launcher and a qualified SSR Service runtime.

## [2.0.0] - 2025-09-28

### Changed

- Raised minimum PHP version to >= 8.2. No public API changes.

## [1.1.0] - 2025-09-26

### Changed

- Updated SSR integration:
    now uses `@codemonster-ru/ssr-service` instead of `@codemonster-ru/ssr`.

### Notes

- Please ensure you have installed the new NPM package:
    ```bash
    npm uninstall @codemonster-ru/ssr
    npm install @codemonster-ru/ssr-service
    ```

## [1.0.3] - 2025-09-25

### Added

- Automatic default value substitution in the constructor (`transport`, `mode`, `script`, `cwd`, ​​`url`, etc.).
- Support for the `--cli-mode` flag for CLI SSR launch (prevents freezes in dev mode).
- Flexible control over preload flags (`disable_preload`, `disable_js_preload`, `disable_css_preload`, `disable_font_preload`, `disable_image_preload`).

### Changed

- Local rendering always uses the user project's `cwd` (by default, `getcwd()`).
- The CLI config and arguments have become consistent: all values ​​are passed strictly via flags.
- Improved error message if the SSR script is not found.

## [1.0.2] - 2025-09-24

### Changed

- Namespace changed from `Codemonster\SsrBridge\ProcessHelper` to `Codemonster\Ssr\ProcessHelper`.

## [1.0.1] - 2025-09-24

### Changed

- Namespace changed from `Codemonster\SsrBridge` to `Codemonster\Ssr`.

## [1.0.0] - 2025-09-23

### Added

- Initial stable release of **codemonster-ru/ssr-bridge**.
- `Bridge` class with support for:
    - **Local SSR**: run Node.js SSR script via `proc_open`.
    - **HTTP SSR**: send JSON payload to remote Node.js SSR server.
- `ProcessHelper` utility for safe command execution.
- PHPUnit tests with `unknownModeThrows` check.
- GitHub Actions workflow for CI (`.github/workflows/tests.yml`).
- Documentation (`README.md`) with installation and usage examples.
- Packagist metadata: keywords for PHP and SSR usage.

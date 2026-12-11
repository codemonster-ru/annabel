# Changelog

All notable changes to `codemonster-ru/http-client` will be documented in this file.

## [2.0.0] - 2026-12-12

- Breaking: the stock stream transport returns the original HTTP redirect response without following it and accepts HTTP and HTTPS endpoints only.
- Keep custom transports available for applications with explicitly approved redirect policies.

## [1.0.0] - 2026-06-10

- Initial HTTP client, response, stream transport, and tests.

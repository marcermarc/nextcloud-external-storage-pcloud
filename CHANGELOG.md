# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.6.0] - 2026-12-19

### Changed

- Replace the Worker callback allowlist with a five-minute pairing code and explicit confirmation of the Nextcloud origin. Only the Worker callback is registered with pCloud.
- Add automatic status checks and cancellation in the administrator session. Internal Nextcloud instances can connect without exposing a callback.
- Upgrade the app and Worker together. Restart any pending 0.5.0 logins. Existing mounts, direct OAuth and manual tokens remain supported.
- Document direct deployment from GitHub with Cloudflare Workers Builds, including branch settings, watch paths and runtime secrets.

### Fixed

- Reject malformed folder listings, download links and upload confirmations. Check staging file status before committing writes.
- Make Docker test scripts portable across Windows and Linux checkouts and supply missing Nextcloud server types to Psalm.
- Set readable permissions on the packaged app even when building from a private checkout.

### Security

- Bind approval to the browser and the initiating origin. Limit code attempts to five and check a server-side verifier before a one-time exchange.
- Encrypt temporary authorization codes and request the bearer token only during redemption. Expire unfinished pairings automatically.

## [0.5.0] - 2026-12-19

### Added

- Optional shared pCloud OAuth through a separate Cloudflare Worker with an exact HTTPS callback allowlist and regional token exchange.
- Browser-bound login, short-lived one-time tickets and a server-side verifier. The Worker uses SQLite-backed Durable Objects and a rate limit binding.
- Worker settings, German translations, integration tests and a deployment guide. Existing direct OAuth and manual tokens remain supported.

## [0.4.0] - 2026-12-19

### Added

- Move and rename files and folders across directories. Replace files in a single rename.
- Report free space from pCloud quota and respect permissions on incoming shares.
- Select saved administrator connections as separate storage backends, reconnect, verify, disconnect or import a previous OAuth connection.
- Run regression tests against an isolated Nextcloud 35 installation.

### Changed

- Use Nextcloud's HTTP client with bearer authentication, disk-backed transfers and per-mount folder indexes. The bundled SDK is no longer needed.

### Fixed

- Check the configured root remotely, preserve timestamps and distinguish missing paths from service failures.
- Reject invalid regions and folder IDs, propagate failed uploads and check transferred sizes.
- Correct append and non-truncating write modes, deletion results and OAuth feedback.

## [0.1.4]

- Corrected CSRF validation for the settings form.

## [0.1.3] - 2026-12-16

### Added

- Interactive pCloud OAuth sign-in: administrators can register the pCloud Client ID/Secret in the admin settings and connect a pCloud account via the authorization-code flow (routes `oauth#start` and `oauth#callback`).

### Security

- The OAuth callback validates the `state` parameter with a constant-time comparison before exchanging the authorization code.
- The admin credentials form submits a CSRF request token; the save endpoint requires an admin session.

## [0.1.2] - 2026-12-12

### Fixed

- Register the pCloud backend after `files_external` loads, without implementing its internal provider interface.

## [0.1.1] - 2026-12-12

### Fixed

- Declare the app as a filesystem extension so Nextcloud loads the pCloud backend.

## [Unreleased]

### Added

- First release

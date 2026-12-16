# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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

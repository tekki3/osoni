# Release Notes

This document summarizes releases starting with 1.0.1. The 1.0.1 notes below
describe changes since the `v1.0.0` Git tag; they do not announce a release.
For detailed development entries, see [CHANGELOG.md](CHANGELOG.md).

For each future release, add a new section above the previous release, starting
with the next version number (1.0.2, 1.0.3, and so on). Mark it as unreleased
until published, then replace that status with its release date. Summarize
user-facing changes, upgrade steps, and known limitations relative to the
previous release.

## 1.0.1 — Unreleased

### Added

- **Role-based authorization:** assign and revoke application-defined user
  roles and require a role on protected web and API routes. Role checks do not
  replace record-level authorization.
- **Greek and Cyrillic PDF text:** supported characters use embedded DejaVu Sans
  Mono fonts and searchable Unicode mappings. Unsupported characters and
  missing glyphs are rejected; complex text shaping is not supported.
- **A4 PDF layouts:** create portrait or landscape documents with custom
  margins, positioned and flowing text, JPEG and PNG images, vector graphics,
  colors, and monospaced, sans-serif, or serif fonts. Columns, styled tables,
  repeating headers and footers, page numbers, and automatic pagination
  support reusable business-document layouts. See the
  [PDF documentation](README.md#pdf-documents) and
  [example](docs/examples/pdf-business-document.php).
- **Project wiki:** added an introductory framework overview and documentation
  links.
- **OsoniMail development capture:** run `php osoni mail:serve` to capture
  local SMTP messages and inspect them in a browser inbox. It binds only to
  `127.0.0.1`, is available only with `APP_ENV=local`, retains up to 500 raw
  messages (10 MiB each) in private storage, and never delivers or forwards
  mail. Listener ports are configurable with `OSONIMAIL_SMTP_PORT` and
  `OSONIMAIL_WEB_PORT` or command-line options. The example environment routes
  application mail to the local capture service.

### Changed

- Replaced the vendored Swagger UI with a native interactive API explorer.
  Existing OpenAPI definitions and CLI export remain available. The explorer
  supports scalar parameters and JSON object bodies; use an OpenAPI client for
  complex parameter serialization.
- Tightened the API documentation page's content security policy by removing
  the inline-style exception.

### Upgrade notes

- Review and apply the new user-role migration before using roles. Back up the
  database and follow the production migration procedure in the
  [README](README.md#role-based-authorization). Roles are not assigned
  automatically to existing users.
- Deploy the bundled PDF fonts and their
  [license](framework/documents/fonts/LICENSE.txt) with the framework. PDFs
  using proportional fonts or Greek or Cyrillic text are larger because the
  fonts are embedded. PNG images require the native `gd` and `zlib` extensions.
  Existing two-argument PDF tables retain their original layout; pass table
  options to use styled tables with repeating headers.
- Existing `.env` files are not changed. To route local app mail into
  OsoniMail, set `SMTP_HOST=127.0.0.1`, `SMTP_PORT=1025`, and
  `SMTP_ENCRYPTION=none`; use the `OSONIMAIL_*_PORT` settings if you change
  the capture listener ports. No database migration is needed.
- Update any custom integrations that reference the removed Swagger UI assets.
  The documentation endpoint remains `/api/docs`.

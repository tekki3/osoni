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
- **Project wiki:** added an introductory framework overview and documentation
  links.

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
  containing Greek or Cyrillic text are larger because the fonts are embedded.
- Update any custom integrations that reference the removed Swagger UI assets.
  The documentation endpoint remains `/api/docs`.

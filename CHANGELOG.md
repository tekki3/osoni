# Changelog

Notable changes to Osoni are recorded here.

## Unreleased

### Added

- Read `.xlsx` workbooks with the native `ExcelReader`, select worksheets,
  handle headers, and convert workbook data through the existing `Data`
  writers.
- Generate parameterized SQL insert statements with
  `Data::insertStatements()`.
- Generate a migration from existing table structures using
  `php osoni make:migration:import <name>`. The importer supports SQLite,
  MySQL, PostgreSQL, and SQL Server; it excludes Osoni's migration ledger,
  copies no row data, and does not change the source database. Generated DDL
  is driver-specific and should be reviewed before applying to a fresh
  database.
- Add `php osoni mail:serve`, a local-only SMTP capture server with a browser
  inbox. It is restricted to `APP_ENV=local`, binds to loopback, keeps the
  newest 500 raw messages (up to 10 MiB each) in private storage, and does not
  deliver or forward mail. Configure listener ports with `OSONIMAIL_SMTP_PORT`
  and `OSONIMAIL_WEB_PORT`; `.env.example` routes local application mail to
  the capture server.

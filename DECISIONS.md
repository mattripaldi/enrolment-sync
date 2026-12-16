# Decisions

## First row wins inside the file

The brief says the first occurrence of the same email, course, and role wins, and also says never to overwrite with older data. Those disagree when a later row is newer.

Inside one file, the first row wins. A later row is `duplicate_in_file` when its `source_updated_at` is newer or equal, and `stale_source` when it is older. Both are skipped. Against the database, `stale_source` means the incoming `source_updated_at` is strictly older, and the stored row is kept.

An equal timestamp is not older. If the other fields differ, the row is an update. If every field matches, it is unchanged, so importing the same file twice writes nothing.

## Rows the file does not mention are left alone

The action list has no delete, and a stale row must stay. Deleting enrolments that are absent from the file would also delete a good row when the export is partial or the only row for that person was rejected. After import, every accepted row matches the file. Anything else is untouched.

## One enrolment per email and course

A role clash is two rows in the same file with the same email and course and different roles. Every one of those rows is `role_conflict_in_file`, including an extra copy of the same role, and the stored row is not changed. One newer row on its own, with a different role from the database, is an ordinary update.

Invalid rows are classified first and then ignored by the duplicate and role checks.

## Reason codes that the brief does not name

Empty required fields are `missing_field`. A non-empty email that is not a valid address is `invalid_email`. An unknown role or status is `missing_field`, because the reason list has no code for a bad enum. The check order is missing field, invalid email, bad role or status, bad date, then end before start. The first failure is the one reported.

`ends_at` equal to `starts_at` is allowed. A date PHP would silently roll over, such as `2026-02-31`, is `bad_date`.

## Normalisation

Emails are trimmed and lowercased. `USER15@EXAMPLE.COM` and `user15@example.com` are the same person. Course codes are trimmed and uppercased. Display names are trimmed and internal whitespace is collapsed. Case and apostrophes stay, so `O'Brien` is stored as `O'Brien`.

Names are stored on the enrolment. The same email can carry a different name on another course. There is no separate people table.

## Timestamps

A value with no offset is read as `Pacific/Auckland`, daylight saving included, and stored as `timestamptz` (UTC). A value that already has `Z` or a numeric offset is accepted and converted, because the instant is explicit. Several exporters will send one.

## Messy files

Extra columns, including `notes`, are ignored. Headers may be aliases such as `email_address`, `firstname`, `course`, `start`, or `updated_at`. A completely blank line is not a data row and does not use a line number. A missing required column fails the whole file. A row that is larger than 1MB is treated as a malformed CSV.

## Concurrency and preview tokens

An import takes a Postgres advisory lock. A second import fails immediately instead of waiting, so the two cannot interleave a read and a write.

The CLI applies directly. The API and MCP have to preview first. `apply` accepts only a token that preview issued, and only once. `rejects.csv` still works after apply. Previews older than a day are deleted on the next import.

A dry run classifies inside a transaction and rolls it back, so staged rows do not remain. The JSON report is only `line`, `action`, and `reason`.

## UI limit

The browser is sent at most 1000 rows. The summary counts, and `rejects.csv`, cover the whole file. The CLI streams the report with a database cursor so a 200,000 row file stays under `memory_limit=128M`.

## Docker image

`php:8.4-cli` does not include `pdo_pgsql`, so the API service is built from that image and the extension is installed there. Compose still starts Postgres 16, the API, and the Node UI.

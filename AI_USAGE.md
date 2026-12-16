# AI usage

Cursor Grok wrote the implementation in this repo: the import core, CLI, HTTP API, React UI, MCP server, tests, and these docs. I treated the output as a draft and checked it against the brief and against Postgres.

The code stays in one PHP core on purpose. No framework, no Composer package, and no extra layers around PDO or `fgetcsv`. The UI is one React page.

## Where the draft was wrong

`DateTimeImmutable::createFromFormat` accepts `2026-02-31` and rolls it forward to 3 March. A first version would have stored that as a real date. I printed the parsed value in a one-off PHP script and saw the overflow. Parsing now requires the formatted value to equal the input, and `tests/import_test.php` asserts that `2026-02-31` is `bad_date`.

The rejects download used the `STDOUT` constant. That constant exists in the CLI and not in the web SAPI. `GET /api/rejects` returned 500 with `Undefined constant "STDOUT"`. The handler now writes the CSV with `fpassthru`, and `tests/api_test.php` requests that URL.

A first reading of the duplicate rule let a later, newer row replace the earlier one. The brief says the first occurrence wins, so the later row is `duplicate_in_file` even when its `source_updated_at` is newer. The test that imports Ann and then a later Bea keeps Ann.

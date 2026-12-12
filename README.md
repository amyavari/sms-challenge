# SMS Challenge

A Laravel service for accepting SMS from customers and delivering them through pluggable
operators. Built as an interview challenge.

The service:

- creates users and accounts, and tracks credit with an append-only ledger;
- accepts bulk **normal** SMS batches and single-recipient **express** SMS;
- validates, de-duplicates and charges atomically before queueing messages;
- refunds failed chunks and records timed-out normal SMS as unknown;
- recovers messages left `processing` by a dead worker and requeues or refunds them;
- sends through operator drivers, with weighted provider selection and provider failover for
  express messages;
- exposes batch and message reports as JSON:API.

Requests use the demo `X-User-Id` header for identification. Messages live in PostgreSQL, with
`messages` as a TimescaleDB hypertable; sending runs on queued jobs.

## Documentation

- [HTTP API](docs/api.md) — endpoints, inputs, responses, status codes and error shapes
- [UML diagrams](docs/diagrams/) — architecture, sequences, data model, message states and workflows
- [Decisions and assumptions](docs/decisions.md)
- [Remaining features and known gaps](docs/remaining-features.md)

## Running

Requirements: PHP 8.4+, Composer, PostgreSQL with TimescaleDB.

```bash
composer setup
composer dev
```

Docker development and production compose files are included.

## Tests — developed test-first

The project was built test-first with Pest: each behaviour was written as a failing test before the
implementation. The suite is the executable specification for the hard parts, not just smoke tests
for the endpoints.

Operators are replaced with a deterministic fake, so timeout and latency paths run without real
HTTP calls or sleeping. Architecture tests guard the codebase's conventions and forbidden
dependencies.

```bash
./vendor/bin/pest     # test suite
composer test         # tests + lint, refactor, static analysis and type coverage
```

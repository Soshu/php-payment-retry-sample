# PHP payment retry safety — standalone demonstration

A small, fictional PHP example showing how to keep payment submission safe when an external provider accepts a request and local persistence or ancillary logging fails. This is a newly created AI-assisted demonstration for review, not production client code. No customer identifiers, credentials, real APIs, or proprietary repositories are included.

## Requirements and run

PHP 8.2+ with PDO and PDO SQLite. No Composer packages required.

```sh
php -l Payment.php
php -l tests.php
php tests.php
```

## Design

- The store creates one durable operation key per invoice, before the external request. The SQL uniqueness constraints ensure retries use the same operation key.
- The gateway contract requires identical requests carrying the same key to have at most one payment side effect. The fake in the tests implements this contract; it does not actually charge anything.
- Acceptance is persisted before the ancillary audit event. A retry after an audit failure skips the gateway; a retry after an ambiguous provider response or failed acceptance write reuses the same provider key.
- The operation records acceptance for processing, **not** settlement or a paid invoice. A real workflow must reconcile the provider's final status.
- The response boundary returns generic messages and a correlation ID, leaving internal details in a private log.

## Tests

The included CLI tests cover duplicate submissions, a simulated timeout after provider acceptance, a failed local acceptance write, failed ancillary audit work, invalid input and conflicting amounts. Each failure is injected by a test double. Tests use SQLite in memory. The sample does not simulate simultaneous processes; a production integration should add concurrency and real gateway contract tests.

## Production considerations

This is deliberately not a payment SDK, web app, or deployment template. A production system must authenticate and authorize access, derive invoice amounts and currency server-side, scope the operation to the correct merchant/account/invoice, validate provider responses, enforce gateway idempotency semantics and their retention window, reconcile uncertain payment status via provider lookup/webhooks, define retry and reconciliation policies, and protect audit/log data. A provider that cannot guarantee idempotency requires a different recovery design. SQLite is used only to make the example portable.

## Verification

The five included tests passed on PHP 8.2.36 (WebAssembly runtime with PDO SQLite). Native PHP and concurrent multi-process execution were not tested.

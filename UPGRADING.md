# Upgrading NVL Payments

## 8.0.0

Targets PHP 8.4, Laravel 13, and `nvl/core:^8.0`. Upgrade the selected NVL package closure together to `^8.0`.

- `nvl/ownership` integration has been removed; enforce host order ownership and authorization inside `PaymentManagementAccess` and `ExistingPaymentOwnership` (and use Core's optional `SoftOwnership` helper where record-level ownership checks apply).
- `PaymentRefund` hides `internal_note` from default array/JSON serialization while keeping direct attribute access.

## Historical notes · Payments connection fallback, Checkout retries and attachment guards

The base migration (`2026_09_28_000001_nvl_payments_create_payments_tables`) now uses `nvl-payments.connection`, falling back to `nvl-core.connection`, like the later Payments migrations and models. Hosts that set `nvl-payments.connection`, or neither option, need no action. A host that set only `nvl-core.connection` and already ran the base migration holds `nvl_payments_attempts`, `nvl_payments_operations`, `nvl_payments_refunds` and `nvl_payments_webhook_events` on the default connection, while the models and later migrations use the Core connection. Before running `php artisan migrate`, check where each `nvl_payments_*` table exists, keep them all on one connection (move the four base tables during a write freeze if needed) and set `nvl-payments.connection` to that connection explicitly. Hosts that published the base migration should change their copy's `getConnection()` to return `Nvl\Support\Config\PackageStorage::connection('payments')`.

`FakePaymentGateway` now reports scripted Stripe SDK exceptions as `ProviderUnavailable` or `ProviderRefused`, as the production adapter does. Update host tests that script a `Stripe\Exception\*` and expect that class. A hosted Checkout creation that timed out or was rate limited is now repeated by the next `start()` with the same order snapshot and return URLs inside the checkout window, instead of requiring reconciliation.

## Unreleased · UTC payment expiry and validated order identities

`nvl_payments_attempts.expires_at` is now stored as a UTC instant at second precision and read back as a UTC `Carbon` instance. Earlier releases stored the application-timezone wall clock. Hosts whose `app.timezone` has always been `UTC` need no data change. Any other host must convert existing rows once, during a write freeze (stop queue workers, webhooks and scheduled reconciliation) and before serving the new release, using the timezone the rows were written under. On PostgreSQL:

```sql
UPDATE nvl_payments_attempts
SET expires_at = (expires_at AT TIME ZONE 'Europe/Sofia') AT TIME ZONE 'UTC'
WHERE expires_at IS NOT NULL;
```

On SQLite, read each raw non-null value, parse it with `Carbon::parse($raw, $timezone)` and write `->utc()->format('Y-m-d H:i:s')`. Substitute your configured table name, connection and timezone. A wall clock written inside a daylight-saving overlap was already ambiguous; the conversion picks one offset, so reconcile open attempts expiring in that hour. Code that formats `expires_at` or the projected `expiresAt` without `->setTimezone(...)` now sees UTC values. `last_synced_at` and `last_reconcile_attempt_at` are unchanged.

Host `PaymentOrderProvider` implementations must return order references and revisions that are nonblank valid UTF-8, contain no NUL byte and are at most 255 characters; other values now throw `InvalidArgumentException` from the `OrderPaymentSnapshot` constructor. Existing rows are unaffected.

## 7.5.0 · Public API, Stripe diagnostics and integration guides

Set `webhooks.url` to the exact registered public HTTPS URL and run `nvl:payments:doctor --strict --stripe --format=json` before enabling live acceptance. Configure the expected Stripe country and default currency when required.

Use the [Payment Element integration](docs/embedded-checkout.md), [host ledger contract](docs/host-ledger.md), and [go-live and restore guide](docs/operations.md). The ledger contract kit exercises idempotency, replay and projection failure recovery against the host binding. [Stripe endpoint list](https://docs.stripe.com/api/webhook_endpoints/list) · [Stripe API versioning](https://docs.stripe.com/api/versioning)

## 7.4.0 · Stripe customers and signed webhook inbox

Apply the additive customer and inbox migration. Set `webhooks.connection` and `webhooks.queue` for an asynchronous worker. Register the exact event allowlist from `PaymentWebhooks::eventTypes()` in Stripe. Schedule `nvl:payments:retry` for webhook and ledger recovery.

Enable `webhooks.route` for the package receiver, or call `PaymentWebhooks::enqueue()` from a host route with the raw request body and Stripe signature. Existing `process()` integrations can keep their original call.

Enable `customers.enabled` only where the host has a trusted signed-in customer reference. Pass that reference as the fourth argument to `EmbeddedPayments::start()`. Custom provider adapters can implement the separate `PaymentCustomerGateway` capability. [Stripe webhook signing](https://docs.stripe.com/webhooks/signature) · [Stripe customer creation](https://docs.stripe.com/api/customers/create)

## 7.3.0 · Host ledger and per-payment refunds

Apply the additive ledger outbox migration. Bind `PaymentLedgerProjector` to mirror facts into host records. Use a unique fact receipt and commit it atomically with the ledger changes. Throw when projection fails so the fact remains recoverable. Run the ledger retry entry point regularly.

Allocate split-tender refunds in the host and use a distinct stable operation UUID for each allocation. Add literal host reason mappings under `refund_reasons` where Stripe has an equivalent. Keep the original host reason on the ledger. [Stripe refund creation](https://docs.stripe.com/api/refunds/create) · [Stripe refund lifecycle](https://docs.stripe.com/refunds#refunds-that-require-action)

## 7.2.0 · Embedded Payment Element and capture modes

Apply the additive embedded attempt migration. Configure the publishable key for the Stripe account mode and authorize `start_embedded`, `settle_embedded`, `close_embedded` and `recover_embedded` through the host management contract.

Generate a globally unique attempt UUID on the host and reuse it when retrying the same immutable order snapshot. Use the returned client secret only on the authorized checkout page. Call `EmbeddedPayments::settle()` from the host to confirm payment. Keep the reservation when Stripe is unreachable or the intent is still processing. Stripe-confirmed cancellation releases the reservation.

The adapter pins Stripe API version `2026-10-28.endive` for `allowed_payment_method_types`. [PaymentIntent creation](https://docs.stripe.com/api/payment_intents/create) · [Checkout creation](https://docs.stripe.com/api/checkout/sessions/create) · [PaymentIntent cancellation](https://docs.stripe.com/api/payment_intents/cancel)

## 7.1.0 · Provider safety and financial storage

Check live deployments for matching `stripe.livemode`, account and Stripe API key, then explicitly set `allow_live`. Preserve the prior `allowed_currencies` configuration when accepting currencies besides EUR. Configure minimums in integer minor units.

Run provider-bound operations after the Payments connection commits. Host error handlers can retry `ProviderUnavailable` with the original operation identity. Inspect the Stripe code on `ProviderRefused` before changing configuration or inputs.

Financial rollbacks are guarded. Apply the same guard to any previously published host copy of the original migration. Use the flag only on expendable data, since it permits the financial tables to be dropped. A database-wide fresh rebuild can drop tables without invoking individual migration rollbacks. Preserve payment attempts, operations, refunds, receipts and migration history in a consistent backup. Restore attempts before operations and refunds, then receipts and associated host records. Reconcile Stripe activity after the backup point before resuming writes.

## NVL Light native service boundary

Target Laravel 13 and Testbench 11. Replace package Actions and thin workflow interfaces with `PaymentCheckout`, `PaymentAuthorizations`, `PaymentRefunds`, `PaymentReconciliation`, `PaymentWebhooks` and `PaymentReadService`. Consumers own their Actions, data and HTTP routes. Mutation services return refreshed models; checkout/provider/read facts are documented native arrays. Refund takes `(PaymentAttempt|string $attempt, int $amountMinor, string $reason, ?string $note, string $operationId, Authenticatable $actor)` and returns `PaymentRefund`.

Native operations now reload Eloquent actors before host authorization. Doctor no longer requires the consumer route name `nvl.payments.webhook`; webhook processing must start outside an ambient Payments transaction.

Register a consumer webhook route calling `PaymentWebhooks::process($rawPayload, $signature)`; the service now owns signature verification. Remove package route/controller/middleware imports, passive result value-object imports, old workflow bindings and the retired Tenancy bridge. Preserve existing operation UUIDs, Stripe metadata, journals and owner adoption. The validated `OrderPaymentSnapshot` retains its exact JSON fingerprint shape. See the current README for integration. Earlier version notes below describe historical releases.

## Checkout, capture and reconciliation corrections

No schema or data change. A Checkout request Stripe refuses outright now releases the order: its attempt becomes `failed` with no Session and no reservation, and its operation `failed`. Attempts left `reserved` by such a refusal before this release are not rewritten; release them through reviewed host tooling after confirming Stripe holds no Session for their operation key. Timeouts and other uncertain failures still stay reserved.

Gateway payment facts no longer count a released hold as a refund. Attempts that stayed `authorized` because a canceled, expired or partially captured authorization was rejected as a mismatch synchronize on the next webhook or `nvl:payments:reconcile`. A custom `PaymentGateway` must report `refundedAmountMinor` for captured money only.

`nvl:payments:reconcile` no longer aborts with an `OwnershipViolation` when one native owner is refused system admission; it reports the refusal, continues and exits non-zero. Stored Checkout expiry now keeps the provider instant in applications whose timezone is not UTC. Malformed attempt IDs raise `ModelNotFoundException` on every driver, and `resolveException` rejects a malformed operation UUID before any provider read.

## Earlier financial readiness checks

Doctor now fails strict readiness for incomplete monetary columns, invalid local payment/refund bounds and aggregate live refund reservations above the original payment. It inspects the configured writer even when a read replica is clean or stale, emits only boolean results, and fails closed on source errors. It does not repair ledger rows, add database CHECK constraints, or certify remote provider agreement. Review and reconcile a reported inconsistency through the host's authorized recovery process.

Refund notes now require valid UTF-8 without NUL and at most 65,535 bytes, matching the portable native TEXT capacity. Null and empty strings remain distinct, and accepted bytes are unchanged for idempotency. Invalid notes raise the existing primitive-input `InvalidArgumentException` before provider reads or financial reservation. Existing stored notes are neither truncated nor rewritten; review nonportable historical values before retrying those exact inputs after upgrade.

## 6.0.1 consolidation patch

When Ownership is installed, this package requires version 6.0.1 or later. Ownership remains optional. Update the installed NVL dependency closure together so Composer can select compatible patches.

This patch introduces no schema migration or data conversion. Keep existing model subclasses, ownership declarations, adoption cursors and queued payloads. Existing source transactions, immutable owner checks and legacy exception contracts are retained. Deploy with the normal configuration-cache rebuild and worker restart; a completed adoption does not need to be repeated.

## Major 6 ownership rollout

Support native owner declarations and captured provider workflows without a Tenancy dependency. Preserve order/payment identities, webhook idempotency, host policies and explicit adoption.

Upgrade the selected NVL dependency closure together to `^6.0`. Ordinary unowned hosts retain the default unscoped declarations and need no ownership context. For isolation, use the installed Ownership README and UPGRADING guide, exact configured subclasses and reviewed adoption before accepting traffic. Disabling or removing Ownership is not rollback; Core retains durable denial guards. Keep existing tenant IDs and migration history. The explicit Tenancy bridge remains deprecated through major 6; its retirement is a separate reviewed migration no earlier than major 7.


## Consumer contracts, committed events and runtime policy (5.x)

Prefer focused public interfaces in constructor injection; native implementations remain container defaults and host prebindings win. Returned models are documented identity/data handles: use package contracts for reads/writes and capability-specific batch readers instead of direct package queries. Enable the shipped Core PHPStan include in your host; do not invoke the suite workbench static audit command in a consumer.

Events now carry immutable schemaVersion=1 and scalar/DTO snapshots. Replace model-bearing event fields with the IDs listed in [events](docs/events.md); load only through an authorized public reader when needed. Only six declared legacy `*Event` names are retained as PHP aliases for major 5, removal no earlier than major 6. Migrate exact imports/listeners/fakes to canonical names, replace suffix wildcard patterns explicitly, drain old queued payloads, rebuild event caches and restart workers. Framework Verified/PasswordReset remain native classes. Source-connection callbacks are process-local after-commit publication, not a durable outbox or exactly-once delivery.

Package failures have a marker and optional response metadata. Opt into Core's JSON renderer deliberately; preserve existing host handlers and request-locale selection. Missing required host adapters produce `binding_required`/500; genuine configured authorization denial retains native handling. See the README error table and required-bindings section where applicable.

Factories ship in runtime package mappings for host tests. Ordinary make may persist parents; withoutParents()->make creates detached fixtures. Supply persisted native owners/parents and active tenants explicitly, retain source revisions, and never treat a factory row as a real storage/provider/workflow effect. Core's optional installer publishes common config without enabling features; strict Doctor and explicit deployment cache/worker steps belong in the host release process. The PHP 8.4/Laravel 13 local Dagger release gate and fresh public Composer installation passed for 5.0.0. Additional compatibility legs need separate evidence; hosts must verify their own adoption.


## Major 5: runtime gateway fake

Historical 5.x note. In 7.x the fake scripts the documented native fact arrays (and lists of refund fact arrays), not value objects, and no package Actions exist.

`Nvl\Payments\Testing\FakePaymentGateway` implements the existing PaymentGateway without changing the production provider, Action constructors or gateway signatures. Install it with `fake($container)` before constructing host services; late replacement affects new resolutions. It requires the Core major 5 runtime FakeCalls helpers, queues explicit per-method FIFO results/exceptions and records named arguments before every attempt. Use null scripts for expireCheckout and actual native value objects for typed responses. Wrong types, unsupported names and exhausted scripts fail clearly; predicates receive immutable Core FakeCall records. No schema or data migration is required. See [Testing your app](README.md#testing-your-app), and retain real lifecycle and transport coverage.

Payments is a new optional package with no previous NVL Payments schema. Install it separately from `nvl/laravel-suite`; it needs only Core among NVL packages. Existing Billing subscriptions and Cashier customer models remain independent.

Before enabling an existing application's first Payments deployment, choose one migration source, bind `PaymentOrderProvider`, `PaymentManagementAccess`, and `ExistingPaymentOwnership`, configure the Stripe account and Payments-specific signed webhook, and run `nvl:payments:doctor --strict`. Keep Payments disabled until its schema and host policy are ready. Exercise Checkout, capture, refund, webhook replay, and reconciliation in Stripe test mode before live money movement.

If importing historical payments, require host ownership proof for every Stripe reference. Do not migrate an existing transaction merely because its amount matches an Order. Preserve operation UUIDs, attempt records, and refund history when changing the host Order schema or Stripe configuration; unresolved operations require reconciliation before new mutations.

## Shared Doctor integration

The loaded package provider now contributes its existing inspection checks to Core's `nvl:doctor --strict --format=json`. In family 7, register `Nvl\Support\Providers\DoctorServiceProvider` in the host first; it is not auto-discovered. The package command remains available. The shared gate fails errors and, in strict mode, warnings; no data upgrade is required for diagnostics.

## Next major: isolated schema identities

This is a breaking schema identity change. Back up storage and migration history, pause writes/workers, install this code with automatic package migrations disabled, and select one owner for migrations (vendor or published).

The `nvl:schema:*` commands ship through the 6.x line only. Family 7 does not register them, so complete this step before upgrading to 7.

```sh
php artisan nvl:doctor --strict --format=json
php artisan nvl:schema:upgrade --package=payments --claim-legacy --migration-owner=vendor --dry-run --format=json
php artisan nvl:schema:upgrade --package=payments --claim-legacy --migration-owner=vendor --format=json
```

The command validates released columns and relational keys plus creating migration history, renames owned legacy tables to the effective `tables.*` targets and rewrites exact package migration identities while retaining batches and unrelated host records. It refuses foreign/incomplete shapes and conflicting targets. Explicit old table mappings retain those names; remove them when choosing new defaults. A second run is empty.

Declare each published path and canonical identity explicitly in `nvl-core.migrations.published`; retimestamped history also needs an exact `legacy` mapping. Use `--migration-owner=vendor` after manually archiving declared copies outside loaded paths, or `--migration-owner=published` after manually replacing executable copies with current migration code and disabling vendor loading. The plan verifies ownership and preserves batches; checksums do not automatically claim files. Modified host copies remain host-owned. No migration files or stored morph types are rewritten.

DDL transactions apply per connection. Inspect dry-run warnings for split storage. After a failure, inspect completed steps before resuming. Schema-qualified rename targets require an explicit host schema move first. Re-enable your selected migration owner, run `nvl:schema:preflight` with the same selected paths and connection, then migrate remaining package changes and rerun Doctor before resuming writes. See the suite upgrade guide for shared owner/locale inputs, Core option defaults and one-major deprecation rules.

## Tagged consumer PHP boundary

Historical 5.x note. The Actions and the package webhook endpoint named below were removed by the NVL Light boundary at the top of this guide; use the native services and a consumer-owned webhook route.

Use source `@api` workflows, extension contracts, and value types for application integration. Direct use of untagged implementations or `@internal` members is unsupported. This classification keeps existing concrete Action signatures and runtime behavior; it does not authorize package model persistence, ad hoc queries, relation traversal, or generic model serialization. Returned models are identity/result handles with only the explicitly declared in-memory read fields described in the README.

The implementation Actions `ProcessPaymentsWebhookAction`, `ReconcilePaymentAction` are explicitly internal. Deliver provider webhooks to the configured package webhook endpoint and run `nvl:payments:reconcile` for reconciliation; use `StartCheckoutAction`, `RecoverCheckoutAction`, and the supported payment mutation Actions for application workflows.

## Major 5: focused workflow contracts

Historical 5.x note. These workflow contracts, `PaymentReadContract` and the concrete Actions no longer exist in 7.x; inject the native services listed at the top of this guide.

Application services can now inject `Nvl\Payments\Contracts\StartCheckoutContract`, `AttachExistingPaymentContract`, `RecoverCheckoutContract`, `CapturePaymentContract`, `CancelAuthorizationContract`, `RefundPaymentContract`, and `ResolvePaymentExceptionContract` instead of their matching final concrete Actions. Inject `PaymentReadContract` instead of `PaymentReadService` for authorized order timelines. Each interface copies the current public method and result type; the nullable refund note remains a required argument.

These additions require no schema or data migration. Existing concrete constructors and workflow behavior remain supported through major 5. Defaults are transient conditional bindings, preserving host instances and closures registered before discovery. Late replacement affects newly resolved application services. Keep `PaymentGateway`, `PaymentOrderProvider`, `PaymentManagementAccess`, and `ExistingPaymentOwnership` for existing integration responsibilities; internal orchestration dependencies remain package-owned. See the README for constructor injection and host test substitution.

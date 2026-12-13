# Changelog


All notable changes to `nvl/payments` are documented here.

## [Unreleased]

## [8.1.0] - 2026-12-13

<!-- NVL GENERATED CHANGES START -->
### Changed

- align nvl/activity and all remaining packages with PostgreSQL morph safety, --json doctors, and extendable factories
<!-- NVL GENERATED CHANGES END -->

## [8.0.1] - 2026-12-10

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden all 26 packages, sync v8 docs and Boost skills for production
<!-- NVL GENERATED CHANGES END -->

## [8.0.0] - 2026-12-09

### Breaking Changes

- Advance to NVL Light family 8.0.0 and remove multi-tenant `nvl/ownership` isolation, adoption adapters, and `HasOwnership` model coupling.

## [7.7.1] - 2026-12-07

### Fixed

- Reconciliation (the scheduled `nvl:payments:reconcile`, `EmbeddedPayments::settle()` and a `start()` after the window) no longer cancels an embedded manual-capture authorization once its checkout window has passed. Only unpaid intents (`requires_payment_method`, `requires_confirmation`, `requires_action`) are canceled on expiry; previously a valid authorization was voided and the host's later `capture()` failed.
- The base Payments migration now resolves its connection like the later migrations and every model (`nvl-payments.connection`, falling back to `nvl-core.connection`). With only `nvl-core.connection` set, the base tables were created on the default connection and the later migrations failed. See UPGRADING.
- An uncertain hosted Checkout creation (timeout, connection or server failure, rate limit, concurrent request) no longer blocks the order permanently. While the checkout window is open, the next `start()` with the same order snapshot and return URLs repeats the original Stripe request with its stored idempotency key and expiry, so Stripe returns the original Session if one was created. Only a parameter refusal (HTTP 400) of that repeat releases the reservation; credential, permission, local and idempotency refusals keep it.
- `checkout.expires_in_minutes = 30` no longer makes every hosted Checkout fail as `ProviderRefused`. The shortest window now ends 31 minutes after reservation, so it still meets Stripe's 30 minute minimum when the Session is created; longer windows are unchanged.
- `PaymentCheckout::attach()` expires the order's open hosted Session with Stripe confirmation before recording a payment taken elsewhere, and refuses while another attempt holds or may still collect the order's money, an embedded checkout reserves the order or a Checkout creation is unresolved. It also serializes with a concurrent checkout start. Previously a phone payment could be attached while the shopper could still pay the open Checkout, producing two captured attempts.
- The reconciliation sweep and the native owner worklist skip attempts Stripe can no longer change (canceled, expired, and failed without any Stripe identity) unless one of their journal operations is unresolved, so terminal history no longer spends Stripe calls or the `max_attempts` budget. `--payment` still reconciles any attempt.

### Changed

- A rate-limited hosted Checkout creation (HTTP 429 reported as `ProviderUnavailable`, or a raw `RateLimitException` from a custom SDK binding) stays reserved and is repeated with the same idempotency key instead of releasing the order. The Stripe adapter already reported rate limits as retryable; the README listed them among released refusals.
- `FakePaymentGateway` reports a scripted Stripe SDK exception (`Stripe\Exception\ApiErrorException`) as `ProviderUnavailable` or `ProviderRefused`, exactly as the Stripe adapter does. Other scripted exceptions are still thrown unchanged; host tests that expected the raw SDK exception must expect the Payments exception.
- The Stripe adapter reports an idempotency parameter mismatch (`IdempotencyException`) as `ProviderRefused` with `stripeCode` `idempotency_error` instead of `null`.

<!-- NVL GENERATED CHANGES START -->
### Changed

- Waves 1-3 correctness, security, curl reuse, and skill fixes across 15 packages
<!-- NVL GENERATED CHANGES END -->

## [7.7.0] - 2026-11-17

### Fixed

- `OrderPaymentSnapshot` rejects order references and revisions that are not valid UTF-8, contain NUL bytes or exceed 255 characters, before any reservation or provider call. Previously a NUL byte silently truncated the persisted immutable order identity while Stripe received the original value, and oversized values failed on PostgreSQL after side effects began.
- Payment attempt `expires_at` is stored and read as a UTC instant (new internal `PaymentInstantCast`, also used by the hosted Checkout query update), and Checkout/embedded expiry windows are computed in UTC. With a non-UTC `app.timezone`, an expiry inside a daylight-saving fallback hour no longer reloads one hour off, and embedded windows starting in that hour are no longer extended by an hour.

### Changed

- `PaymentAttempt::$expires_at` and the projected `expiresAt` are now returned in UTC; the instants are unchanged. Existing rows written under a non-UTC `app.timezone` need a one-time conversion, see UPGRADING.

<!-- NVL GENERATED CHANGES START -->
### Changed

- consumer-audit fixes across the suite, UTC timestamps, core/forms release ordering
<!-- NVL GENERATED CHANGES END -->

## [7.6.0] - 2026-11-16

### Changed

- Declare the `ext-ctype` and `symfony/http-foundation` runtime requirements already used by the webhook receiver, inbox and Doctor.

<!-- NVL GENERATED CHANGES START -->
### Changed

- adoption flow, PostgreSQL proof, release health and 7.2 floors
- Merge latest main into consumer PostgreSQL validation
<!-- NVL GENERATED CHANGES END -->

## [7.5.0] - 2026-11-16

- Declare the supported and mockable Payments API and document its SemVer and deprecation policy.
- Verify the Stripe account and exact webhook registration through Doctor, and report queue configuration and inbox backlog.
- Ship the host ledger contract kit, expand fake gateway coverage, and document checkout, deployment, replay and financial recovery.

<!-- NVL GENERATED CHANGES START -->
### Changed

- publish the stable API and Stripe diagnostics
<!-- NVL GENERATED CHANGES END -->

## [7.4.0] - 2026-11-16

- Add optional Stripe customer mappings using a stable host reference and idempotent creation. Reuse existing Stripe customers without rewriting their details.
- Store verified webhook identifiers in a durable inbox, queue canonical Stripe reads, and recover interrupted work with capped claims.
- Add an opt-in signed Stripe endpoint, an explicit asynchronous host intake API, and a webhook recovery sweep.

<!-- NVL GENERATED CHANGES START -->
### Changed

- add customer mappings and the signed webhook inbox
<!-- NVL GENERATED CHANGES END -->

## [7.3.0] - 2026-11-16

- Deliver versioned payment and refund facts after the outer Payments commit through a durable, replayable outbox.
- Allow refunds against a stored payment attempt or Charge ID, retain host reason codes, and preserve per-payment reservation caps.
- Record refund lifecycle transitions and recover failed ledger deliveries using the same fact IDs.

<!-- NVL GENERATED CHANGES START -->
### Changed

- project ledger facts and extend per-payment refunds
<!-- NVL GENERATED CHANGES END -->

## [7.2.0] - 2026-11-16

- Add an authorized Payment Element lifecycle with one immutable PaymentIntent per host attempt UUID. Expose card and wallet details and record quarantined payment mismatches.
- Support `automatic`, `automatic_async` and `manual` capture while preserving the hosted Checkout default and existing manual flow.
- Read before canceling, recover from Stripe unexpected-state races, and release a reservation only on confirmed cancellation.

<!-- NVL GENERATED CHANGES START -->
### Changed

- add embedded payment intents and confirmed cancellation
<!-- NVL GENERATED CHANGES END -->

## [7.1.0] - 2026-11-16

- Refuse live Stripe keys until the deployment opts in with `allow_live`. Readiness checks now validate account and key mode.
- Reject Stripe I/O inside a transaction on the Payments connection. Report network failures, rate limits and server errors as `ProviderUnavailable`, and other provider refusals as `ProviderRefused`.
- Default to EUR with a 50-minor-unit minimum. Support an explicit per-currency minimum and allowed currency list.
- Require `migrations.allow_destructive_rollback` for financial migration rollback.

<!-- NVL GENERATED CHANGES START -->
### Changed

- guard Stripe access and financial storage
<!-- NVL GENERATED CHANGES END -->

## [7.0.3] - 2026-11-13

### Fixed

- Exclude partial-capture authorization reversals from refundable balance accounting and reconcile previously imported reversal entries safely.

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden package runtime safety, PostgreSQL portability and test performance
<!-- NVL GENERATED CHANGES END -->

## [7.0.2] - 2026-11-11

### Fixed

- Release the order when Stripe refuses a Checkout request outright (invalid request, rejected or restricted credential, rate limit): the attempt becomes `failed` and the next `start` creates a new Session. Previously the order stayed reserved with no Session to recover and could never be paid. Uncertain failures still stay reserved.
- Stop counting a released hold as a refund. Stripe reports a canceled, expired or partially captured authorization on the charge as refunded, so cancellation, expiry and captures below half of the hold were rejected as a provider mismatch and left the attempt `authorized`; larger partial captures appeared `partially_refunded`.
- Keep `nvl:payments:reconcile` running when one native owner is refused system admission. The refusal is reported and counted as failed instead of aborting the sweep for every later owner on each run.
- Store the provider Checkout expiry as the same instant when the application timezone is not UTC; `expiresAt` was shifted by the UTC offset.
- Treat a malformed attempt ID as not found in `refund`, `capture`, `cancel`, `recover`, `reconcile` and `resolveException` instead of a PostgreSQL type error, and reject a malformed `resolveException` operation UUID before any lookup or provider read.
- Keep the raw webhook body and signature out of exception traces (`#[\SensitiveParameter]` on `PaymentWebhooks::process`).
- Correct the event documentation's producer link and mark the retired 5.x Action and contract notes in the upgrade guide as historical.

<!-- NVL GENERATED CHANGES START -->
### Changed

- correct checkout expiry, provider rejections and released holds
<!-- NVL GENERATED CHANGES END -->

## [7.0.1] - 2026-11-09

### Changed

- Refresh the inherited Ownership deletion API reference for ordinary models and native pivots.

<!-- NVL GENERATED CHANGES START -->
### Changed

- refresh inherited ownership deletion contracts
<!-- NVL GENERATED CHANGES END -->

## [7.0.0] - 2026-11-03

- Adopt the reviewed NVL 7 family for PHP 8.4+ and Laravel 13, with compatible required and optional NVL peers. Review the package upgrade guide before deployment.

### Changed

- Align NVL peers and consumer contracts on the coordinated 7.x line. Review [UPGRADING.md](UPGRADING.md) for adoption and application-owned integration requirements.

### Fixed

- Prevent concurrent refunds from over-reserving captured funds by reading current reservations under the existing payment lock.
- Fail strict Doctor readiness on invalid local monetary balances or incomplete financial columns, using private writer-side boolean probes; document destructive financial rollback and host recovery obligations.
- Validate portable refund-note byte capacity, UTF-8 and NUL exclusion before provider access or financial reservation, preserving accepted bytes and UUID replay.

## [6.0.1] - 2026-10-21

### Changed

- Use the shared Ownership resource backfill while preserving native record keys, financial references and reviewed provider mappings.
- Require optional Ownership >=6.0.1 when installed so new shared backfill callers cannot resolve an older runtime.

## [6.0.0] - 2026-10-20

### Release fixes

- Include the existing native ownership default in published common configuration.

### Changed

- Support native owner declarations and captured provider workflows without a Tenancy dependency. Preserve order/payment identities, webhook idempotency, host policies and explicit adoption.
- Align required/development NVL peers on `^6.0`, optional peer conflicts on major 6, and `dev-main` on `6.x-dev`. Review [UPGRADING.md](UPGRADING.md) before rollout.

## [5.0.1] - 2026-10-08

### Changed

- Correct published-family verification and adoption guidance for local Dagger CI; runtime contracts are unchanged.


## [5.0.0] - 2026-10-08

### Added

- Add a runtime FakePaymentGateway with exact native methods, instance-owned FIFO scripting, immutable named call records and explicit container installation; no Stripe or persistence execution occurs in the fake.

- Add seven focused management Action contracts and `PaymentReadContract` for constructor injection and host workflow substitution, with transient conditional defaults that preserve host bindings and existing concrete APIs.

### Changed

- Classify the supported consumer PHP surface with explicit source annotations and restrict package model handles to declared identity and in-memory read fields; preserve existing workflow behavior and concrete signatures.
- Adopt lockstep major 5 with required and development NVL peer floors of `^5.0`.
- Move configuration, env inputs and public package names to the canonical NVL namespace.
- Remain an optional installation outside the 21-member suite metapackage.
- Review [UPGRADING.md](UPGRADING.md) before adopting the new names and infrastructure boundaries.

## [2.0.0] - 2026-09-28

### Added

- Optional one-time Stripe order payments with hosted Checkout, signed webhooks, manual final capture, cancellation, existing-payment attachment, and full or partial refunds.
- Durable idempotent operations, conservative refund reservations, reconciliation, doctor diagnostics, and host-owned authorization contracts.
- Opt-in migrations, independent Billing coexistence, and packaged consumer guidance.

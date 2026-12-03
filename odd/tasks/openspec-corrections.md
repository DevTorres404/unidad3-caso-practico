# Feature: OpenSpec corrections and middleware hardening

## Objective

Correct the inconsistencies and gaps found in the OpenSpec review and add an explicit, normative middleware design where each service needs it.

## Problem

The OpenSpec baseline is strong but currently has contradictions that would make independent implementations diverge:

- Event envelope required by `service-communication` is not used by the event examples in other specs.
- Internal and authentication endpoint contracts are incomplete.
- Several acceptance criteria use non-deterministic "or" outcomes.
- The gateway boundary is contradicted by host-port exposure in `docker-compose.yml`.
- Booking expiration has two competing authorities and confirmation is not explicitly synchronous across services.
- Reliable publishing is required without an outbox or publisher-confirm mechanism.
- Event cancellation does not define booking compensation.
- Middleware requirements are implicit and scattered.

## Why

Implementers must be able to follow one deterministic contract per behavior. Middleware is the enforcement point for correlation, authentication, internal trust, idempotency, ownership, deduplication, retries, and DLQ routing.

## Scope

In scope:

- `openspec/specs/**` normative requirements, contracts, envelopes, and acceptance criteria.
- `openspec/changes/mvp-ticketing-platform/**` design, tasks, and traceability.
- `openspec/config.yaml` authoring rules.
- `docker-compose.yml` host-port boundary for non-gateway services and infrastructure.

Out of scope:

- Implementing Laravel middleware code or wiring it into service runtimes. This change only defines the normative pipeline and its implementation tasks.
- Frontend implementation.
- New product features beyond the corrections listed here.

## Constraints

- Keep Spanish neutral/professional register used by the existing specs.
- Do not invent new domain states unless required for event-cancellation compensation.
- Do not weaken the existing concurrency guarantees.
- Every new requirement must be testable and traceable.
- Only the gateway may be publicly reachable among backend services; service debug ports, databases, Redis, and RabbitMQ bind to loopback.

## Checklist

- [x] T1. Wrap every event example in the standard envelope (`message_id`, `event_type`, `occurred_at`, `correlation_id`, `producer`, `payload`).
- [x] T2. Add missing contracts: internal booking lookup, availability confirm/release payloads, gateway auth login/me.
- [x] T3. Remove non-deterministic "or" outcomes from normative requirements and acceptance criteria; choose one status per case.
- [x] T4. Enforce the gateway boundary in `docker-compose.yml` and in `REQ-COM-01`.
- [x] T5. Define bookings as the single expiration authority and make booking confirmation synchronously verify seat confirmation.
- [x] T6. Add transactional outbox and publisher-confirm requirements for producing services.
- [x] T7. Define `event.cancelled` compensation for PENDING and CONFIRMED bookings and for SOLD seats.
- [x] T8. Add a normative middleware matrix, design pipeline order, and implementation tasks.
- [x] T9. Specify ownership/authorization for booking, payment, and ticket reads and cancellations.
- [x] T10. Apply minor cleanups: audit queues, REQ traceability, baseline-spec note, unused `version`, message retention.

## Acceptance Criteria

- A reader can implement any endpoint or consumer from the spec without choosing between two response codes.
- Every published event example validates against the same envelope schema.
- Every internal route names its token middleware; every protected route names its auth/user-context middleware; every mutable endpoint names its idempotency middleware; every consumer names deduplication and retry/DLQ middleware.
- Only `api-gateway` is publicly reachable among backend services; service debug ports, databases, Redis, and RabbitMQ bind to `127.0.0.1`.
- Booking confirmation cannot produce CONFIRMED tickets without a successful seat confirmation.
- Producing services persist events in an outbox in the same transaction as domain state.
- `event.cancelled` compensation is explicit for every booking state and for seats.

## Verification

- Structural grep checks for flat event examples, ambiguous normative "or" wording, missing middleware names, and host-port exposure.
- JSON snippets in specs are valid JSON.
- Cross-file references resolve (internal booking endpoint, auth endpoints, middleware names, event names).
- No unrelated file is modified.

## Authorized Scope

Correct OpenSpec artifacts and the gateway port boundary only. No Laravel code, no frontend code, no new runtime infrastructure.

## Route

Delegated writer (`general`) because the change touches more than 10 non-trivial documentation and configuration files. Orchestrator follow-up fixed cross-file contradictions found by the gatekeeper.

## Progress

- Created: 2026-12-03
- Status: completed
- Delegated writer updated 12 OpenSpec and Compose files.
- Follow-up fixes: normative middleware matrix fully translated to Spanish; gateway boundary wording aligned with loopback debug ports; `ValidateInternalServiceTokenMiddleware` removed from `payments-service` because it exposes no internal routes; `event.cancelled` publisher corrected in `seat-availability`; `REQ-BKG-06` and `REQ-TKT-01` made deterministic; design now states that PENDING and CONFIRMED event-cancellation paths publish `booking.cancelled`; databases, Redis, and RabbitMQ bound to loopback; user-facing event-cancellation reason and RFC 7807 sample text normalized to Spanish.
- Validation evidence: standard envelope fields present in event examples; 12-row middleware matrix present; internal booking endpoint present; outbox tables defined for `events-service`, `bookings-service`, and `payments-service`; no `Seat.version`; deterministic status codes for idempotency, confirmation, cancellation, conflict, and timeout; only the gateway is publicly reachable among backend services. All Markdown JSON fences (11) parse as JSON, and `docker-compose.yml` plus `openspec/config.yaml` parse as YAML.

## Next Step

None. Corrections are complete and ready for review.

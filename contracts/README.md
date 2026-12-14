# Proposed contracts, version 0.1

These interfaces are independently designed for the new platform. They do not describe an existing API or implement a server.

- `extension-manifest.schema.json`: metadata for declarative recipes, trusted PHP packages and isolated connectors. Only the manifest is represented; no loader or sandbox exists in this pack.
- `run-event.schema.json`: durable platform event envelope and event-specific payload shapes.
- `chat-api.openapi.json`: OpenAPI 3.1 contract for conversation creation, run creation/snapshot/replay and cancellation. Other platform endpoints are outside this first slice.

Examples contain synthetic data. Package names, provider classes and connector IDs are illustrative, not downloadable releases. SDK `^1.0` denotes a proposed future contract target, not an existing published package. Verify compatibility and version-range semantics in the installation pipeline.

Validate schemas and examples in a development Python virtual environment using the pinned top-level validator requirements in `scripts/requirements-contracts.txt`, then run `python scripts/check_contracts.py`. This checks contract shape and rejection examples. It does not prove tenant authorization, secret redaction, provider correctness, extension security or runtime behavior; those need the implementation tests specified in the delivery plan.

Capability declarations are requests, not grants. Unknown capabilities/fields are rejected by schema, but operational trust, signatures, content limits, resource ACL, approval and isolation checks are separate code requirements. A string field can still contain sensitive content, so schema validation is not a replacement for safe output mapping and redaction.


The original `/v1` OpenAPI remains a proposed external contract, not a claim of
implemented bearer endpoints. The local authenticated-cookie M2A routes are
documented in docs/14–18 and tested in the application. `m2a-capabilities.json`
tracks implemented local capabilities and explicit availability limits, including
exact reasoning, xAI REST and conversation lifecycle. It is not a provider account
entitlement or a signed production attestation.


Identity/manual-entitlement foundation (contract30):
`identity-management-event.schema.json` is a proposed version1 local journal
envelope; `payment-reported-event.schema.json` is a record-only, financially
unverified event, not proof of payment. No public webhook, connector or CRM
transmission is enabled. Stable IDs and verified scope do not grant access.

## Credit economics v1 (local proposed extension boundary)

`credit-settlement.schema.json` and `examples/credit-settlement.event.json` define
a minimized versioned/idempotent settlement projection. The source is the scoped
immutable credit ledger, not raw provider payloads. Monetary values are decimal
integer strings in currency nanounits; credits are integer internal units. The
contract explicitly denies payment receipt, Core licensing and external delivery.
Future modules must use an authorized projection/service and durable deduplication,
not query internal tables or transmit the management journal by default. See
`docs/31-CREDIT-ECONOMICS.md`; no CRM/webhook sender is installed.

## Exact commercial money v1

`money-v1.schema.json` / `examples/money.v1.json` represent signed integer-string
minor units, currency and its verified minor-unit scale. This is separate from
provider currency nanocosts and internal credit units in credit-settlement.
`Commerce\Money` rejects unknown currencies/excess precision; conversion and
cash rounding are not implied. Changing an installation default never converts
historical amounts. No payment, FX or public billing endpoint is enabled by this
contract. See contract65 for the supported currency subset and source facts.

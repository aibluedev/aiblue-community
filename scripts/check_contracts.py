"""Validate proposed contracts, local M2A v2 and explicitly saved event evidence.
This does not issue live API requests.

Install scripts/requirements-contracts.txt in a development virtual environment.
Run from any directory: python scripts/check_contracts.py
"""

from copy import deepcopy
import json
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker
from openapi_spec_validator import validate


ROOT = Path(__file__).resolve().parents[1]


def read(relative):
    return json.loads((ROOT / relative).read_text(encoding="utf-8"))


def main():
    manifest_schema = read("contracts/extension-manifest.schema.json")
    event_schema = read("contracts/run-event.schema.json")
    for schema in (manifest_schema, event_schema):
        Draft202012Validator.check_schema(schema)

    manifest_validator = Draft202012Validator(
        manifest_schema, format_checker=FormatChecker()
    )
    event_validator = Draft202012Validator(
        event_schema, format_checker=FormatChecker()
    )
    checked = []

    def accepts(label, validator, value):
        validator.validate(value)
        checked.append(label)

    def rejects(label, validator, value):
        errors = list(validator.iter_errors(value))
        if not errors:
            raise AssertionError(f"Invalid example accepted: {label}")
        checked.append(label)

    money_validator = Draft202012Validator(read("contracts/money-v1.schema.json"))
    Draft202012Validator.check_schema(money_validator.schema)
    money = read("examples/money.v1.json")
    accepts("exact currency-aware money", money_validator, money)
    for field, value in [("amount_minor", 1234567), ("amount_minor", "-0"), ("minor_unit", 2), ("currency", "ZZZ")]:
        invalid = {**money, field: value}
        rejects("invalid money " + field + str(value), money_validator, invalid)

    for name in (
        "document-draft.recipe.json",
        "trusted-package.manifest.json",
        "remote-connector.manifest.json",
    ):
        accepts(name, manifest_validator, read("examples/" + name))

    for name in ("message-delta.event.json", "run-completed.event.json"):
        accepts(name, event_validator, read("examples/" + name))

    recipe = read("examples/document-draft.recipe.json")
    value = deepcopy(recipe)
    value["capabilities"].append("secrets.read")
    rejects("unknown capability", manifest_validator, value)
    value = deepcopy(recipe)
    value["trusted_php"] = {"composer_package": "example/unsafe", "provider": "Unsafe"}
    rejects("PHP declaration in recipe", manifest_validator, value)
    value = deepcopy(recipe)
    value.pop("recipe")
    rejects("missing kind-specific payload", manifest_validator, value)
    value = deepcopy(recipe)
    value["on_install"] = "execute arbitrary code"
    rejects("unknown executable hook", manifest_validator, value)
    value = deepcopy(recipe)
    value["version"] = "latest"
    rejects("unversioned release", manifest_validator, value)
    value = read("examples/remote-connector.manifest.json")
    value["remote"]["endpoint"] = "http://127.0.0.1/"
    rejects("endpoint injection into manifest", manifest_validator, value)

    event = read("examples/message-delta.event.json")
    value = deepcopy(event)
    value["run_id"] = "not-a-uuid"
    rejects("invalid run identifier", event_validator, value)
    value = deepcopy(event)
    value["sequence"] = 0
    rejects("nonpositive sequence", event_validator, value)
    value = deepcopy(event)
    value["data"]["provider_key"] = "example-only-not-a-credential"
    rejects("unexpected event payload field", event_validator, value)
    value = deepcopy(event)
    value["type"] = "run.completed"
    rejects("event type/payload mismatch", event_validator, value)
    value = deepcopy(event)
    value["occurred_at"] = "tomorrow"
    rejects("invalid timestamp", event_validator, value)

    run_id = event["run_id"]
    cases = {
        "run.started": {"attempt_id": run_id, "model_id": "deployment-verified-model"},
        "citation.added": {
            "source_version_id": run_id,
            "citation_id": run_id,
            "label": "Authorized source, page 1",
            "page": 1,
            "excerpt": "Example source text.",
        },
        "approval.required": {
            "approval_id": run_id,
            "tool_id": "partner.calendar-connector.create-event",
            "summary": "Create the user-requested calendar event",
            "expires_at": "2026-10-23T20:05:00Z",
        },
        "usage.updated": {
            "input_tokens": 200,
            "output_tokens": 50,
            "cached_input_tokens": 0,
            "accounting": "pending",
        },
        "run.cancelled": {"reason": "user_requested", "accounting": "pending"},
        "run.failed": {
            "error": {
                "code": "provider_unavailable",
                "message": "The provider could not complete this request.",
                "request_id": run_id,
                "retryable": False,
            },
            "accounting": "pending",
        },
        "run.reconciling": {"reason": "provider_outcome_unknown"},
    }
    for event_type, data in cases.items():
        value = deepcopy(event)
        value["type"] = event_type
        value["data"] = data
        accepts(event_type, event_validator, value)

    m2_schema = read("contracts/m2a-run-event.schema.json")
    blueprint_schema = read("contracts/project-blueprint.schema.json")
    for schema in (m2_schema, blueprint_schema):
        Draft202012Validator.check_schema(schema)
    m2_validator = Draft202012Validator(m2_schema, format_checker=FormatChecker())
    value = {"schema_version": 2, "run_id": run_id, "sequence": 1, "occurred_at": "2026-10-24T14:00:00Z", "type": "message.delta", "data": {"text": "Original M2A fixture"}}
    accepts("M2A v2 envelope", m2_validator, value)
    value["data"]["secret"] = "forbidden"
    rejects("M2A unknown sensitive payload", m2_validator, value)
    context = {"schema_version": 2, "run_id": run_id, "sequence": 2, "occurred_at": "2026-10-24T14:00:00Z", "type": "context.supplied", "data": {"documents": [{"source_version": run_id, "name": "synthetic.pdf", "extraction": {"pages": 6, "extracted_pages": 6}, "supplied_characters": 10191, "supplied_pages": [1,2,3,4,5,6], "supplied_chunks": 12, "strategy": "all_extracted_text", "analysis_verified": False}], "analysis_verified": False}}
    accepts("supplied full document context is distinct from verified analysis", m2_validator, context)
    bad = deepcopy(context); bad["data"]["analysis_verified"] = True
    rejects("supplied context cannot certify model attention", m2_validator, bad)
    bad = deepcopy(context); bad["data"]["documents"][0]["supplied_pages"] = [33]
    rejects("supplied page coverage respects parser bounds", m2_validator, bad)
    live_path = ROOT / "docs/evidence/m2a/ux-context-events.json"
    if live_path.exists():
        for i, actual in enumerate(json.loads(live_path.read_text())["events"]):
            accepts(f"real stored context/citation event {i+1}", m2_validator, actual)
    bp_validator = Draft202012Validator(blueprint_schema, format_checker=FormatChecker())
    bp = {"schema_version": 1, "id": "synthetic.example", "version": "1.0.0", "name": "Synthetic", "profile": {"id": run_id, "digest": "0" * 64}, "modules": ["chat"], "branding": {"title": "Synthetic", "theme": "neutral", "mark": "chat"}, "knowledge_requirements": [], "identity_options": ["invitation"], "commercial": {"entitlement": "unpaid-local"}}
    accepts("blueprint reference-only contract", bp_validator, bp)
    bp["credentials"] = {"key": "forbidden"}
    rejects("blueprint embedded credentials", bp_validator, bp)

    management_schema = read("contracts/identity-management-event.schema.json")
    payment_schema = read("contracts/payment-reported-event.schema.json")
    for schema in (management_schema, payment_schema):
        Draft202012Validator.check_schema(schema)
    management = Draft202012Validator(management_schema, format_checker=FormatChecker())
    m = {"id": run_id, "schema_version": 1, "type": "profile.updated", "subject_user_id": 1, "actor_id": 1, "scope": {"tenant_id": None, "workspace_id": None}, "idempotency_key": "synthetic", "occurred_at": "2026-10-27T12:00:00Z", "data": {"fields": ["name"]}}
    accepts("identity minimal durable event", management, m)
    bad = deepcopy(m); bad["secret"] = "forbidden"
    rejects("identity envelope rejects extra credential field", management, bad)
    bad = deepcopy(m); bad["scope"]["workspace_id"] = run_id
    rejects("identity workspace requires tenant scope", management, bad)
    financial = Draft202012Validator(payment_schema, format_checker=FormatChecker())
    p = {"schema_version": 1, "provider": "synthetic", "external_id": "receipt-1", "type": "payment.reported", "user_id": 1, "scope": "installation", "amount_minor": 100, "currency": "BRL"}
    accepts("record-only payment event", financial, p)
    bad = deepcopy(p); bad["scope"] = "workspace"
    rejects("payment workspace requires identifier", financial, bad)
    bad = deepcopy(p); bad["amount_minor"] = -1
    rejects("payment amount integer minor units", financial, bad)
    bad = deepcopy(p); bad["provider_token"] = "forbidden"
    rejects("payment event rejects provider token", financial, bad)

    path = ROOT / "contracts/chat-api.openapi.json"
    api = read("contracts/chat-api.openapi.json")
    validate(api, base_uri=path.as_uri())
    checked.append("OpenAPI 3.1 document and local schema reference")
    operation_ids = []
    for path_item in api["paths"].values():
        for method in ("get", "post", "put", "patch", "delete"):
            if method in path_item:
                operation_ids.append(path_item[method]["operationId"])
    if len(operation_ids) != len(set(operation_ids)):
        raise AssertionError("Duplicate OpenAPI operationId")
    checked.append("unique operation identifiers")

    credits_schema = read("contracts/credit-settlement.schema.json")
    Draft202012Validator.check_schema(credits_schema)
    credits = Draft202012Validator(credits_schema, format_checker=FormatChecker())
    c = read("examples/credit-settlement.event.json")
    accepts("versioned local credit settlement", credits, c)
    for key, value in (("charged_credits", -1), ("covered_cost_nanos", 0.1), ("customer_payment_received", True), ("core_license_granted", True), ("delivery", "external"), ("workspace_id", "invalid")):
        bad = deepcopy(c); bad[key] = value
        rejects("credit settlement rejects " + key, credits, bad)
    bad = deepcopy(c); bad["access_token"] = "synthetic-not-a-token"
    rejects("credit settlement excludes credentials", credits, bad)

    c2_schema = Draft202012Validator(read("contracts/m2a-run-event.schema.json"), format_checker=FormatChecker())
    c2 = read("examples/c2-not-dispatched.event.json")
    accepts("C2 proven-unsent event", c2_schema, c2)
    bad = deepcopy(c2); bad["data"]["usage_reported"] = True
    rejects("C2 unsent does not fabricate a receipt", c2_schema, bad)
    bad = deepcopy(c2); bad["data"]["provider_key"] = "synthetic-only"
    rejects("C2 unsent event excludes secret fields", c2_schema, bad)
    stop = deepcopy(c2); stop["type"] = "run.stop_requested"; stop["data"] = {"display_state": "stopped", "provider_cancellation": "cooperative_transport_close", "usage_may_be_charged": True}
    accepts("C2 stop boundary event", c2_schema, stop)
    bad = deepcopy(stop); bad["data"]["provider_cancellation"] = "guaranteed_no_charge"
    rejects("C2 stop cannot promise free upstream cancellation", c2_schema, bad)

    license_schema = read("contracts/core-license-payload-v2.schema.json")
    Draft202012Validator.check_schema(license_schema)
    license_validator = Draft202012Validator(license_schema, format_checker=FormatChecker())
    invalid = {"schema_version": 2, "product": "core-premium", "project_id": "project-settings-are-not-rights"}
    rejects("project binding does not constitute tenant license", license_validator, invalid)
    warning = {"schema_version": 2, "run_id": "00000000-0000-4000-8000-000000000001", "sequence": 1, "occurred_at": "2026-10-28T18:00:00Z", "type": "governance.result", "data": {"version": 1, "delivery": "warned", "codes": ["unsupported_full_document_review_claim"], "output_sha256": "0"*64, "checks": {k: "not_verified" for k in ["document_coverage_claim", "evidence_inference_labels", "decision_eligibility", "missing_information", "unsupported_claims", "critical_contradictions", "action_authorization"]}, "limitations": "synthetic structural check", "comprehension_verified": False, "snapshot_digest": "0"*64, "run_outcome": "completed"}}
    new_events = Draft202012Validator(read("contracts/m2a-run-event.schema.json"), format_checker=FormatChecker())
    accepts("document governance warning event", new_events, warning)
    bad = deepcopy(warning); bad["data"]["prompt"] = "must not appear"
    rejects("governance event excludes private prompts", new_events, bad)
    bad = deepcopy(warning); bad["data"]["comprehension_verified"] = True
    rejects("structural warning never certifies comprehension", new_events, bad)

    owner_schema = read("contracts/core-owner-evaluation-proof-v1.schema.json")
    Draft202012Validator.check_schema(owner_schema)
    owner_validator = Draft202012Validator(owner_schema, format_checker=FormatChecker())
    owner = {"schema_version":1,"scope":"owner-authorized-internal-evaluation","authorization_id":run_id,"authorized_by_user_id":1,"origin":"https://pilot.example.test","installation_id":"synthetic-installation","tenant_id":run_id,"workspace_ids":[run_id],"core_packages":[{"id":"synthetic","version":"1","sha256":"a"*64,"bytes":100}],"not_before":1,"expires_at":None,"revoked":False,"commercial_production_license":False,"auto_routing_authorized":False,"conformance_38_approved":False}
    accepts("owner evaluation permits explicit indefinite validity",owner_validator,owner)
    for field in ["commercial_production_license","auto_routing_authorized","conformance_38_approved"]:
        bad=deepcopy(owner);bad[field]=True
        rejects("owner evaluation does not grant "+field,owner_validator,bad)
    bad=deepcopy(owner);bad["project_id"]=run_id
    rejects("owner right is installation tenant scoped not issued by a project",owner_validator,bad)
    bad=deepcopy(owner);bad["core_source"]="forbidden"
    rejects("owner proof excludes private Core text",owner_validator,bad)

    print(json.dumps({
        "status": "passed",
        "checks": len(checked),
        "details": checked,
        "scope": "schemas/examples plus explicitly stored local M2A context/citation events when present; not a live API request",
    }, indent=2))


if __name__ == "__main__":
    main()

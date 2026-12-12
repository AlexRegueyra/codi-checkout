"""Local tests: DynamoDB + SSM mocked with moto, Pey API stubbed. No AWS account needed."""

import base64
import hashlib
import hmac
import importlib
import json
import os
import sys
import time

import boto3
import pytest
from moto import mock_aws

sys.path.insert(0, os.path.join(os.path.dirname(__file__), "..", "lambda"))

WEBHOOK_SECRET = "whsec_" + base64.b64encode(b"test-secret-bytes").decode()
STORE_KEY = "store-key-123"


@pytest.fixture
def h(monkeypatch):
    monkeypatch.setenv("AWS_DEFAULT_REGION", "us-east-1")
    monkeypatch.setenv("TABLE_NAME", "charges")
    with mock_aws():
        boto3.client("dynamodb").create_table(
            TableName="charges",
            KeySchema=[{"AttributeName": "pk", "KeyType": "HASH"}],
            AttributeDefinitions=[{"AttributeName": "pk", "AttributeType": "S"}],
            BillingMode="PAY_PER_REQUEST",
        )
        ssm = boto3.client("ssm")
        for name, value in [("pey-api-key", "pey_test"), ("pey-webhook-secret", WEBHOOK_SECRET),
                            ("store-key", STORE_KEY)]:
            ssm.put_parameter(Name=f"/codi-checkout/{name}", Value=value, Type="SecureString")

        import handler
        handler = importlib.reload(handler)
        import providers.pey as pey
        calls = []

        def fake_pey(self, path, payload):
            json.dumps(payload)  # what the real client sends must be JSON-serializable
            calls.append((path, payload))
            if path == "/codi/pn":
                return {"transactionId": f"PNTX{len(calls)}", "codiId": "1" * 20}
            return {"id": f"IDC{len(calls)}", "qrString": "codi://qr", "qrImage": "iVBOR"}

        monkeypatch.setattr(pey.PeyProvider, "_post", fake_pey)
        handler.pey_calls = calls
        yield handler


def api(h, method, path, body=None, headers=None):
    event = {
        "requestContext": {"http": {"method": method}},
        "rawPath": path,
        "headers": headers or {},
        "body": json.dumps(body) if isinstance(body, dict) else body,
    }
    r = h.handler(event, None)
    return r["statusCode"], json.loads(r["body"])


def signed_webhook(h, payload, secret=WEBHOOK_SECRET, ts=None):
    body = json.dumps(payload)
    ts = str(ts or int(time.time()))
    msg_id = "msg_1"
    key = base64.b64decode(secret[len("whsec_"):])
    sig = base64.b64encode(hmac.new(key, f"{msg_id}.{ts}.{body}".encode(), hashlib.sha256).digest()).decode()
    return api(h, "POST", "/webhooks/pey", body,
               {"webhook-id": msg_id, "webhook-timestamp": ts, "webhook-signature": f"v1,{sig}"})


def create(h, amount=100):
    return api(h, "POST", "/charges", {"orderId": "42", "amount": amount}, {"X-Store-Key": STORE_KEY})


def payment(charge_id, tx, amount, qr="IDC1", part=None):
    """Flat payload, our metadata nested under externalMetadata as strings (per Pey docs)."""
    ext = {"chargeId": charge_id}
    if part is not None:
        ext["part"] = str(part)
    return {"type": "codi.qr.payment_received", "amount": amount, "codiQrId": qr,
            "transactionId": tx, "datePaid": int(time.time()), "apiKeyId": "K",
            "metadata": {"clabe": "0" * 18, "externalMetadata": ext}}


def test_create_requires_store_key(h):
    code, _ = api(h, "POST", "/charges", {"orderId": "1", "amount": 10})
    assert code == 401
    assert h.pey_calls == []


def test_create_charge_calls_pey_once(h):
    code, body = create(h, 99.5)
    assert code == 201 and body["status"] == "PENDING" and body["qrImage"] == "iVBOR"
    assert len(h.pey_calls) == 1
    path, payload = h.pey_calls[0]
    assert path == "/codi/qr" and payload["amount"] == 99.5 and payload["expiration"] >= 360
    assert payload["metadata"]["chargeId"] == body["chargeId"]


def test_rejects_bad_amount(h):
    code, _ = api(h, "POST", "/charges", {"orderId": "1", "amount": 0}, {"x-store-key": STORE_KEY})
    assert code == 400


def test_full_payment_marks_paid(h):
    _, c = create(h, 100)
    code, body = signed_webhook(h, payment(c["chargeId"], "tx1", 100))
    assert code == 200 and body["status"] == "PAID"
    code, got = api(h, "GET", f"/charges/{c['chargeId']}", headers={"x-store-key": STORE_KEY})
    assert got["status"] == "PAID" and got["paidTotal"] == 100


def test_partial_then_complete(h):
    _, c = create(h, 100)
    assert signed_webhook(h, payment(c["chargeId"], "tx1", 40))[1]["status"] == "PARTIAL"
    assert signed_webhook(h, payment(c["chargeId"], "tx2", 60))[1]["status"] == "PAID"


def test_duplicate_delivery_counted_once(h):
    _, c = create(h, 100)
    signed_webhook(h, payment(c["chargeId"], "tx1", 50))
    code, body = signed_webhook(h, payment(c["chargeId"], "tx1", 50))
    assert body == {"duplicate": "tx1"}
    _, got = api(h, "GET", f"/charges/{c['chargeId']}", headers={"x-store-key": STORE_KEY})
    assert got["paidTotal"] == 50 and got["status"] == "PARTIAL"


def test_falls_back_to_qr_id_without_metadata(h):
    _, c = create(h, 10)
    p = payment(c["chargeId"], "tx9", 10)
    del p["metadata"]
    assert signed_webhook(h, p)[1]["status"] == "PAID"


def test_bad_signature_rejected(h):
    _, c = create(h, 10)
    other = "whsec_" + base64.b64encode(b"wrong").decode()
    code, _ = signed_webhook(h, payment(c["chargeId"], "tx1", 10), secret=other)
    assert code == 401


def test_stale_timestamp_rejected(h):
    _, c = create(h, 10)
    code, _ = signed_webhook(h, payment(c["chargeId"], "tx1", 10), ts=int(time.time()) - 3600)
    assert code == 401


def test_unknown_route(h):
    assert api(h, "GET", "/nope")[0] == 404


def split(h, charge_id, parts, phones=None):
    return api(h, "POST", f"/charges/{charge_id}/split", {"parts": parts, "phones": phones or []},
               {"x-store-key": STORE_KEY})


def get(h, charge_id):
    return api(h, "GET", f"/charges/{charge_id}", headers={"x-store-key": STORE_KEY})[1]


def test_split_amounts_add_up(h):
    from decimal import Decimal
    parts = h.split_amounts(Decimal("100.00"), 3)
    assert parts == [Decimal("33.33"), Decimal("33.33"), Decimal("33.34")]


def test_split_into_qrs_and_push(h):
    _, c = create(h, 100)
    code, body = split(h, c["chargeId"], 3, ["5512345678", "", ""])
    assert code == 201
    kinds = [p["kind"] for p in body["parts"]]
    assert kinds == ["push", "qr", "qr"]
    assert body["parts"][0]["phoneLast4"] == "5678"
    pn_path, pn_payload = h.pey_calls[1]
    assert pn_path == "/codi/pn" and pn_payload["phoneNumber"] == "5512345678"
    assert pn_payload["expiration"] >= 360 and pn_payload["metadata"]["part"] == 1


def test_split_payments_complete_order(h):
    _, c = create(h, 100)
    _, s = split(h, c["chargeId"], 2, ["5512345678"])
    push, qr = s["parts"]
    # push payment: no codiQrId, no metadata -> resolved through the pn transaction map
    pn = {"type": "codi.pn.payment_received", "amount": 50, "transactionId": push["pushRef"],
          "datePaid": int(time.time()), "metadata": {}}
    assert signed_webhook(h, pn)[1]["status"] == "PARTIAL"
    got = get(h, c["chargeId"])
    assert [p["paid"] for p in got["parts"]] == [True, False]
    # QR payment for part 2, metadata only via qr map
    p2 = payment(c["chargeId"], "tx2", 50, qr=qr["qrRef"])
    del p2["metadata"]
    assert signed_webhook(h, p2)[1]["status"] == "PAID"
    assert [p["paid"] for p in get(h, c["chargeId"])["parts"]] == [True, True]


def test_split_validation(h):
    _, c = create(h, 100)
    assert split(h, c["chargeId"], 1)[0] == 400
    assert split(h, c["chargeId"], 11)[0] == 400
    assert split(h, c["chargeId"], 2, ["123"])[0] == 400
    assert split(h, "nope", 2)[0] == 404
    assert api(h, "POST", f"/charges/{c['chargeId']}/split", {"parts": 2})[0] == 401


def test_cannot_split_after_payment(h):
    _, c2 = create(h, 100)
    signed_webhook(h, payment(c2["chargeId"], "txA", 10, qr="IDC4"))
    assert split(h, c2["chargeId"], 2)[0] == 409


def test_health_reports_provider(h):
    code, body = api(h, "GET", "/health", headers={"x-store-key": STORE_KEY})
    assert code == 200 and body == {"ok": True, "provider": "pey", "providerConfigured": True}
    assert api(h, "GET", "/health")[0] == 401


def test_store_options_reach_provider(h):
    api(h, "POST", "/charges", {"orderId": "7", "amount": 50, "expiresIn": 99999, "account": "BA123"},
        {"x-store-key": STORE_KEY})
    _, payload = h.pey_calls[-1]
    assert payload["expiration"] == 3600 and payload["bankAccountId"] == "BA123"


def test_max_parts_from_store(h):
    _, c = create(h, 100)
    code, _ = api(h, "POST", f"/charges/{c['chargeId']}/split", {"parts": 4, "maxParts": 3},
                  {"x-store-key": STORE_KEY})
    assert code == 400


def test_unknown_provider_webhook(h):
    assert api(h, "POST", "/webhooks/otro", "{}")[0] == 404


def test_provider_switch_is_config_only(h):
    import boto3
    boto3.client("ssm").put_parameter(Name="/codi-checkout/provider", Value="nope", Type="String")
    h._params.clear()
    code, body = api(h, "GET", "/health", headers={"x-store-key": STORE_KEY})
    assert body["ok"] is False and "unknown provider" in body["error"]


def test_split_rejected_phone_falls_back_to_qr(h, monkeypatch):
    import providers.pey as pey
    from providers import ProviderError
    real = pey.PeyProvider._post

    def picky(self, path, payload):
        if path == "/codi/pn" and payload["phoneNumber"] == "5500000000":
            raise ProviderError("Pey 400: ...", user_message="El teléfono no está registrado en Banxico.",
                                rejected=True)
        return real(self, path, payload)

    monkeypatch.setattr(pey.PeyProvider, "_post", picky)
    _, c = create(h, 100)
    code, body = split(h, c["chargeId"], 2, ["5512345678", "5500000000"])
    assert code == 201
    ok, bad = body["parts"]
    assert ok["kind"] == "push"
    assert bad["kind"] == "qr" and bad["qrRef"] and bad["phoneLast4"] == "0000"
    assert bad["pushError"] == "El teléfono no está registrado en Banxico."


def test_provider_rejection_is_readable_400(h, monkeypatch):
    import providers.pey as pey
    from providers import ProviderError

    def refuse(self, path, payload):
        raise ProviderError("Pey 400: ...", user_message="Monto inválido.", rejected=True)

    monkeypatch.setattr(pey.PeyProvider, "_post", refuse)
    code, body = create(h, 100)
    assert code == 400 and body["error"] == "Monto inválido."


def test_provider_outage_is_502(h, monkeypatch):
    import providers.pey as pey
    from providers import ProviderError

    def down(self, path, payload):
        raise ProviderError("Pey unreachable: timeout")

    monkeypatch.setattr(pey.PeyProvider, "_post", down)
    assert create(h, 100)[0] == 502


def test_resplit_while_nobody_paid(h):
    _, c = create(h, 100)
    _, first = split(h, c["chargeId"], 2)
    code, second = split(h, c["chargeId"], 4)
    assert code == 201 and len(second["parts"]) == 4
    got = get(h, c["chargeId"])
    assert got["splitRound"] == 2 and len(got["parts"]) == 4
    assert first["parts"][0]["qrRef"] != second["parts"][0]["qrRef"]


def test_resplit_refused_after_a_payment(h):
    _, c = create(h, 100)
    _, s = split(h, c["chargeId"], 2)
    signed_webhook(h, payment(c["chargeId"], "tx1", 50, qr=s["parts"][0]["qrRef"], part=1))
    assert split(h, c["chargeId"], 3)[0] == 409


def test_old_request_paid_after_resplit_is_flagged_for_refund(h):
    _, c = create(h, 100)
    _, old = split(h, c["chargeId"], 2)
    _, new = split(h, c["chargeId"], 2)
    # someone pays a QR from the first split (metadata says round 1)
    stale = payment(c["chargeId"], "tx-old", 50, qr=old["parts"][0]["qrRef"], part=1)
    stale["metadata"]["externalMetadata"]["round"] = "1"
    stale["metadata"].update(clabe="002180000000003699", bankCode="40002", trackingKey="TRK1")
    assert signed_webhook(h, stale)[1]["status"] == "PARTIAL"
    assert [p["paid"] for p in get(h, c["chargeId"])["parts"]] == [False, False]  # not a current share
    # then both current shares are paid (metadata lost: resolved through the ref link)
    for i, p in enumerate(new["parts"], start=1):
        pay = payment(c["chargeId"], f"tx-new{i}", 50, qr=p["qrRef"])
        del pay["metadata"]
        signed_webhook(h, pay)
    got = get(h, c["chargeId"])
    assert got["status"] == "PAID" and got["overpaid"] == 50
    assert [p["paid"] for p in got["parts"]] == [True, True]
    assert len(got["refunds"]) == 1 and got["refunds"][0]["amount"] == 50


def test_refund_records_payer_account(h):
    _, c = create(h, 100)
    signed_webhook(h, payment(c["chargeId"], "tx1", 100))
    twice = payment(c["chargeId"], "tx2", 100)
    twice["metadata"].update(clabe="002180000000003699", bankCode="40002", trackingKey="TRK2")
    signed_webhook(h, twice)
    r = get(h, c["chargeId"])["refunds"]
    assert r == [{"transactionId": "tx2", "amount": 100, "clabe": "002180000000003699",
                  "bankCode": "40002", "trackingKey": "TRK2"}]


def test_renew_only_unpaid_parts_after_expiry(h):
    _, c = create(h, 100)
    _, s = split(h, c["chargeId"], 2, ["5512345678"])
    push, qr = s["parts"]
    pn = {"type": "codi.pn.payment_received", "amount": 50, "transactionId": push["pushRef"],
          "datePaid": int(time.time()), "metadata": {}}
    signed_webhook(h, pn)
    renew = lambda: api(h, "POST", f"/charges/{c['chargeId']}/renew-parts", {}, {"x-store-key": STORE_KEY})
    assert renew()[0] == 409  # still valid
    h.TABLE.update_item(Key={"pk": f"charge#{c['chargeId']}"}, UpdateExpression="SET expiresAt = :e",
                        ExpressionAttributeValues={":e": 1})
    code, body = renew()
    assert code == 200
    p1, p2 = body["parts"]
    assert p1["paid"] and p1["kind"] == "push" and p1["pushRef"] == push["pushRef"]  # untouched
    assert not p2["paid"] and p2["qrRef"] != qr["qrRef"]
    # the new QR settles the order
    pay = payment(c["chargeId"], "tx2", 50, qr=p2["qrRef"])
    del pay["metadata"]
    assert signed_webhook(h, pay)[1]["status"] == "PAID"
    assert [p["paid"] for p in get(h, c["chargeId"])["parts"]] == [True, True]


def test_renew_turns_expired_push_into_qr(h):
    _, c = create(h, 100)
    split(h, c["chargeId"], 2, ["5512345678"])
    h.TABLE.update_item(Key={"pk": f"charge#{c['chargeId']}"}, UpdateExpression="SET expiresAt = :e",
                        ExpressionAttributeValues={":e": 1})
    _, body = api(h, "POST", f"/charges/{c['chargeId']}/renew-parts", {}, {"x-store-key": STORE_KEY})
    assert body["parts"][0]["kind"] == "qr" and body["parts"][0]["pushExpired"]
    assert "pushRef" not in body["parts"][0]


def test_split_rounds_are_limited(h):
    _, c = create(h, 100)
    for _ in range(h.MAX_SPLIT_ROUNDS):
        assert split(h, c["chargeId"], 2)[0] == 201
    calls = len(h.pey_calls)
    code, body = split(h, c["chargeId"], 2)
    assert code == 429 and body["error"] == "too many splits"
    assert len(h.pey_calls) == calls  # nothing sent to the provider


def test_pushes_to_one_phone_are_limited(h):
    phone = "5512345678"
    for n in range(h.PUSHES_PER_PHONE_PER_HOUR):
        _, c = create(h, 100)
        _, body = split(h, c["chargeId"], 2, [phone, ""])
        assert body["parts"][0]["kind"] == "push"
    _, c = create(h, 100)
    pushes = sum(1 for path, _ in h.pey_calls if path == "/codi/pn")
    code, body = split(h, c["chargeId"], 2, [phone, ""])
    assert code == 201
    first = body["parts"][0]
    assert first["kind"] == "qr" and first["pushError"] == h.PUSH_LIMITED_MESSAGE and first["phoneLast4"] == "5678"
    assert sum(1 for path, _ in h.pey_calls if path == "/codi/pn") == pushes  # no new push
    # another number is not affected, and the phone is never stored in clear
    _, c = create(h, 100)
    assert split(h, c["chargeId"], 2, ["5587654321", ""])[1]["parts"][0]["kind"] == "push"
    items = boto3.resource("dynamodb").Table("charges").scan()["Items"]
    assert not any(phone in json.dumps(i, default=str) for i in items)


def test_payment_survives_a_failed_write(h, monkeypatch):
    """If the database fails while recording a payment, the provider's retry must still count it."""
    _, c = create(h, 100)
    client = h.TABLE.meta.client
    real = client.transact_write_items

    def down(**_):
        raise RuntimeError("database down")

    monkeypatch.setattr(client, "transact_write_items", down)
    with pytest.raises(RuntimeError):
        signed_webhook(h, payment(c["chargeId"], "tx1", 100))
    assert get(h, c["chargeId"])["paidTotal"] == 0
    monkeypatch.setattr(client, "transact_write_items", real)
    signed_webhook(h, payment(c["chargeId"], "tx1", 100))
    got = get(h, c["chargeId"])
    assert got["status"] == "PAID" and got["paidTotal"] == 100 and len(got["transactions"]) == 1


def test_simultaneous_payments_are_all_counted(h, monkeypatch):
    _, c = create(h, 100)
    client = h.TABLE.meta.client
    real = client.transact_write_items
    state = {"nested": False}

    def race(**kw):
        if not state["nested"]:  # another payment is recorded between our read and our write
            state["nested"] = True
            signed_webhook(h, payment(c["chargeId"], "tx-other", 60))
        return real(**kw)

    monkeypatch.setattr(client, "transact_write_items", race)
    signed_webhook(h, payment(c["chargeId"], "tx-mine", 40))
    got = get(h, c["chargeId"])
    assert got["status"] == "PAID" and got["paidTotal"] == 100 and len(got["transactions"]) == 2
    assert got["refunds"] == []


def test_records_expire(h):
    _, c = create(h, 100)
    signed_webhook(h, payment(c["chargeId"], "tx1", 100))
    limit = time.time() + (h.RETENTION_DAYS + 1) * 86400
    items = h.TABLE.scan()["Items"]
    assert len(items) == 3 and all(time.time() < int(i["ttl"]) < limit for i in items)

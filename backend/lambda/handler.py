"""CoDi Checkout backend: a single Lambda behind API Gateway.

Routes:
  GET  /health                (store)    connection check for the plugin's "Test connection"
  POST /charges               (store)    create a charge -> CoDi QR
  GET  /charges/{id}          (store)    read charge status
  POST /charges/{id}/split    (store)    split into N parts: a QR each, or a push to a phone
  POST /webhooks/{provider}   (provider) payment notifications, signature-verified

Everything provider-specific (Pey today) lives in providers/. Configuration, all in
SSM Parameter Store under /codi-checkout/, re-read every 5 minutes (no redeploy needed):
  store-key                      SecureString  shared secret with the WordPress plugin
  provider                       String        optional, default "pey"
  <provider>-api-key, ...        SecureString  the provider's own secrets (see providers/<name>.py)
Per-store options (QR lifetime, destination account, max people when splitting) come
from the plugin settings with every request.
"""

import base64
import hashlib
import hmac
import json
import os
import time
import uuid
from decimal import Decimal

import boto3

import providers
from providers import ProviderError

TABLE = boto3.resource("dynamodb").Table(os.environ["TABLE_NAME"])
SSM = boto3.client("ssm")
PARAM_PREFIX = os.environ.get("PARAM_PREFIX", "/codi-checkout")

DEFAULT_EXPIRATION = 900  # 15 min
MAX_EXPIRATION = 3600
MAX_PARTS = 10
# Abuse limits: splitting can send CoDi payment requests to any phone number, so a store's
# customer must not be able to use it to flood someone's bank app.
MAX_SPLIT_ROUNDS = 3          # first split + 2 changes of plan per charge
PUSHES_PER_PHONE_PER_HOUR = 3  # across all charges; beyond this the person gets a QR instead
PAYMENT_WRITE_ATTEMPTS = 6     # people sharing a bill can pay at the same moment
# Charges hold personal data (last digits of phones, and the CLABE of whoever is owed a refund).
# DynamoDB deletes them by itself after this time; the store's order keeps its own notes.
RETENTION_DAYS = 90
PUSH_LIMITED_MESSAGE = "Este celular ya recibió varias solicitudes de cobro en la última hora; esta parte se paga con QR."

_params = {}
PARAM_TTL = 300  # seconds: config changes in SSM apply within 5 minutes, no redeploy


def secret(name, default=None):
    cached = _params.get(name)
    if cached and time.time() - cached[1] < PARAM_TTL:
        return cached[0]
    try:
        value = SSM.get_parameter(
            Name=f"{PARAM_PREFIX}/{name}", WithDecryption=True)["Parameter"]["Value"].strip()
    except SSM.exceptions.ParameterNotFound:
        if default is None:
            raise
        value = default
    _params[name] = (value, time.time())
    return value


def keep_until():
    return int(time.time()) + RETENTION_DAYS * 86400


def provider():
    return providers.get(secret("provider", default="pey"), secret)


def resp(status, body):
    return {
        "statusCode": status,
        "headers": {"Content-Type": "application/json"},
        "body": json.dumps(body, default=lambda d: float(d) if isinstance(d, Decimal) else str(d)),
    }


def header(event, name):
    for k, v in (event.get("headers") or {}).items():
        if k.lower() == name.lower():
            return v
    return None


def raw_body(event):
    body = event.get("body") or ""
    if event.get("isBase64Encoded"):
        body = base64.b64decode(body).decode()
    return body


def store_authorized(event):
    given = header(event, "x-store-key") or ""
    return hmac.compare_digest(given, secret("store-key"))


def store_options(data):
    """Per-store settings sent by the plugin, clamped to safe ranges."""
    try:
        expires_in = int(data.get("expiresIn") or DEFAULT_EXPIRATION)
    except (TypeError, ValueError):
        expires_in = DEFAULT_EXPIRATION
    try:
        max_parts = int(data.get("maxParts") or MAX_PARTS)
    except (TypeError, ValueError):
        max_parts = MAX_PARTS
    return {
        "expires_in": min(max(expires_in, 360), MAX_EXPIRATION),
        "account": (str(data.get("account") or "").strip() or None),
        "max_parts": min(max(max_parts, 2), MAX_PARTS),
    }


def link_ref(prov, ref, charge_id, part=None, round_=0):
    item = {"pk": f"ref#{prov}#{ref}", "chargeId": charge_id, "round": round_, "ttl": keep_until()}
    if part is not None:
        item["part"] = part
    TABLE.put_item(Item=item)


# ---------------------------------------------------------------- routes

def health(event):
    if not store_authorized(event):
        return resp(401, {"error": "unauthorized"})
    try:
        p = provider()
    except ProviderError as e:
        return resp(200, {"ok": False, "error": str(e)})
    configured = p.is_configured()
    return resp(200, {"ok": configured, "provider": p.name, "providerConfigured": configured})


def create_charge(event):
    if not store_authorized(event):
        return resp(401, {"error": "unauthorized"})
    try:
        data = json.loads(raw_body(event) or "{}")
        amount = Decimal(str(data["amount"])).quantize(Decimal("0.01"))
        order_id = str(data["orderId"])
    except (KeyError, ValueError, ArithmeticError):
        return resp(400, {"error": "amount and orderId are required"})
    if amount <= 0:
        return resp(400, {"error": "amount must be > 0"})

    opts = store_options(data)
    p = provider()
    charge_id = uuid.uuid4().hex
    concept = (data.get("concept") or f"Pedido {order_id}")[:40]
    qr = p.create_qr(amount, concept, opts["expires_in"],
                     {"chargeId": charge_id, "orderId": order_id}, opts["account"])

    now = int(time.time())
    item = {
        "pk": f"charge#{charge_id}",
        "chargeId": charge_id,
        "orderId": order_id,
        "provider": p.name,
        "amount": amount,
        "paidTotal": Decimal("0"),
        "status": "PENDING",
        "qrRef": qr["ref"],
        "qrString": qr.get("qrString", ""),
        "account": opts["account"] or "",
        "expiresIn": opts["expires_in"],
        "createdAt": now,
        "expiresAt": now + opts["expires_in"],
        "transactions": [],
        "ttl": keep_until(),
    }
    TABLE.put_item(Item=item)
    link_ref(p.name, qr["ref"], charge_id)

    return resp(201, {
        "chargeId": charge_id,
        "status": "PENDING",
        "amount": amount,
        "qrString": item["qrString"],
        "qrImage": qr.get("qrImage"),
        "expiresAt": item["expiresAt"],
    })


def get_charge(event, charge_id):
    if not store_authorized(event):
        return resp(401, {"error": "unauthorized"})
    item = TABLE.get_item(Key={"pk": f"charge#{charge_id}"}).get("Item")
    if not item:
        return resp(404, {"error": "not found"})
    body = {k: item[k] for k in (
        "chargeId", "orderId", "amount", "paidTotal", "status", "transactions", "expiresAt"
    )}
    body["parts"] = item.get("parts", [])
    body["splitRound"] = item.get("splitRound", 0)
    body["overpaid"] = max(item["paidTotal"] - item["amount"], 0)
    body["refunds"] = item.get("refunds", [])
    return resp(200, body)


def split_amounts(total, n):
    """Split total into n parts in cents; the last part absorbs the rounding."""
    cents = int(total * 100)
    base = cents // n
    parts = [base] * n
    parts[-1] += cents - base * n
    return [Decimal(c) / 100 for c in parts]


def allow_push(phone):
    """Count a push to this phone in the current hour; False once the hourly limit is reached.
    The number is stored only as a keyed hash (HMAC with the store key), never in clear."""
    hour = int(time.time() // 3600)
    digest = hmac.new(secret("store-key").encode(), phone.encode(), hashlib.sha256).hexdigest()
    try:
        TABLE.update_item(
            Key={"pk": f"pushlimit#{digest}#{hour}"},
            UpdateExpression="ADD sent :one SET #ttl = :ttl",
            ConditionExpression="attribute_not_exists(sent) OR sent < :max",
            ExpressionAttributeNames={"#ttl": "ttl"},
            ExpressionAttributeValues={":one": 1, ":max": PUSHES_PER_PHONE_PER_HOUR, ":ttl": (hour + 2) * 3600},
        )
        return True
    except TABLE.meta.client.exceptions.ConditionalCheckFailedException:
        return False


def split_charge(event, charge_id):
    if not store_authorized(event):
        return resp(401, {"error": "unauthorized"})
    item = TABLE.get_item(Key={"pk": f"charge#{charge_id}"}).get("Item")
    if not item:
        return resp(404, {"error": "not found"})
    # Splitting again ("changed the plan") is allowed while nobody has paid. The previous
    # requests can't be revoked at the provider; they stay payable until they expire, and if
    # one is paid anyway the extra money is flagged for refund (see provider_webhook).
    if item["status"] != "PENDING" or item["paidTotal"] > 0:
        return resp(409, {"error": "this charge can no longer be split"})
    round_ = int(item.get("splitRound", 0)) + 1
    if round_ > MAX_SPLIT_ROUNDS:
        return resp(429, {"error": "too many splits"})

    data = json.loads(raw_body(event) or "{}")
    opts = store_options(data)
    try:
        n = int(data.get("parts", 0))
    except (TypeError, ValueError):
        n = 0
    if not 2 <= n <= opts["max_parts"]:
        return resp(400, {"error": f"parts must be between 2 and {opts['max_parts']}"})
    phones = [str(p or "").strip() for p in (data.get("phones") or [])][:n]
    phones += [""] * (n - len(phones))
    if any(p and not (p.isdigit() and len(p) == 10) for p in phones):
        return resp(400, {"error": "phone numbers must have 10 digits"})

    amounts = split_amounts(item["amount"], n)
    if min(amounts) <= 0:
        return resp(400, {"error": "amount too small to split"})

    p = provider()
    expires_in = int(item.get("expiresIn") or opts["expires_in"])
    account = item.get("account") or opts["account"]
    parts = []
    for i, (amount, phone) in enumerate(zip(amounts, phones), start=1):
        concept = f"Pedido {item['orderId']} parte {i}/{n}"[:40]
        meta = {"chargeId": charge_id, "part": i, "round": round_}
        part = {"part": i, "amount": amount, "paid": False}
        if phone and not allow_push(phone):
            print(json.dumps({"split": "push_limited", "chargeId": charge_id, "part": i}))
            part.update(pushError=PUSH_LIMITED_MESSAGE, phoneLast4=phone[-4:])
            phone = ""
        if phone:
            try:
                push = p.create_push(amount, phone, concept, expires_in, meta, account)
                part.update(kind="push", phoneLast4=phone[-4:], pushRef=push["ref"])
                link_ref(p.name, push["ref"], charge_id, i, round_)
            except ProviderError as e:
                if not e.rejected:
                    raise
                # The provider refused this phone (e.g. not registered in CoDi). Don't fail the
                # whole split (other people may already have a request): give this person a QR.
                print(json.dumps({"split": "push_rejected", "chargeId": charge_id, "part": i,
                                  "reason": e.user_message}))
                part.update(pushError=e.user_message or "phone rejected", phoneLast4=phone[-4:])
                phone = ""
        if not phone:
            qr = p.create_qr(amount, concept, expires_in, meta, account)
            part.update(kind="qr", qrRef=qr["ref"], qrImage=qr.get("qrImage") or "")
            link_ref(p.name, qr["ref"], charge_id, i, round_)
        parts.append(part)

    try:
        _save_split(charge_id, parts, expires_in, round_)
    except TABLE.meta.client.exceptions.ConditionalCheckFailedException:
        return resp(409, {"error": "this charge can no longer be split"})
    return resp(201, {"chargeId": charge_id, "parts": parts})


def renew_parts(event, charge_id):
    """Fresh QR codes for the shares nobody paid once the split expired. Paid shares stay as they are."""
    if not store_authorized(event):
        return resp(401, {"error": "unauthorized"})
    item = TABLE.get_item(Key={"pk": f"charge#{charge_id}"}).get("Item")
    if not item:
        return resp(404, {"error": "not found"})
    parts = item.get("parts") or []
    if not parts or item["status"] == "PAID":
        return resp(409, {"error": "nothing to renew"})
    if int(item.get("expiresAt") or 0) > time.time():
        return resp(409, {"error": "still valid"})

    data = json.loads(raw_body(event) or "{}")
    opts = store_options(data)
    p = provider()
    round_ = int(item.get("splitRound", 0))
    expires_in = int(item.get("expiresIn") or opts["expires_in"])
    account = item.get("account") or opts["account"]
    n = len(parts)
    renewed = 0
    for idx, part in enumerate(parts):
        if part.get("paid"):
            continue
        i = int(part["part"])
        concept = f"Pedido {item['orderId']} parte {i}/{n}"[:40]
        qr = p.create_qr(part["amount"], concept, expires_in, {"chargeId": charge_id, "part": i, "round": round_}, account)
        link_ref(p.name, qr["ref"], charge_id, i, round_)
        if part.get("kind") == "push":
            part["pushExpired"] = True  # the phone request expired: this person now pays by QR
        part.update(kind="qr", qrRef=qr["ref"], qrImage=qr.get("qrImage") or "")
        part.pop("pushRef", None)
        part.pop("pushError", None)
        renewed += 1
    if not renewed:
        return resp(409, {"error": "nothing to renew"})
    try:
        TABLE.update_item(
            Key={"pk": f"charge#{charge_id}"},
            UpdateExpression="SET parts = :p, expiresAt = :e, #ttl = :ttl",
            ConditionExpression="paidTotal = :before",  # a payment that just came in must not be overwritten
            ExpressionAttributeNames={"#ttl": "ttl"},
            ExpressionAttributeValues={":p": parts, ":e": int(time.time()) + expires_in, ":ttl": keep_until(),
                                       ":before": item["paidTotal"]},
        )
    except TABLE.meta.client.exceptions.ConditionalCheckFailedException:
        return resp(409, {"error": "a payment just arrived, try again"})
    return resp(200, {"chargeId": charge_id, "parts": parts})


def _save_split(charge_id, parts, expires_in, round_):
    TABLE.update_item(
        Key={"pk": f"charge#{charge_id}"},
        UpdateExpression="SET parts = :p, expiresAt = :e, splitRound = :r",
        ConditionExpression="paidTotal = :zero",
        ExpressionAttributeValues={":p": parts, ":e": int(time.time()) + expires_in, ":r": round_,
                                   ":zero": 0},
    )


def provider_webhook(event, name):
    p = provider()
    if name != p.name:
        return resp(404, {"error": f"provider '{name}' is not active"})
    body = raw_body(event)
    if not p.verify_webhook(event.get("headers") or {}, body):
        print(json.dumps({"webhook": "bad_signature", "provider": name,
                          "headers": sorted(k.lower() for k in (event.get("headers") or {}))}))
        return resp(401, {"error": "bad signature"})

    payload = json.loads(body)
    print(json.dumps({"webhook": "received", "provider": name, "type": payload.get("type"),
                      "keys": sorted(payload)}))
    payment = p.parse_webhook(payload)
    if payment is None:
        return resp(200, {"ignored": payload.get("type")})

    charge_id = payment.metadata.get("chargeId")
    part = payment.metadata.get("part")
    round_ = payment.metadata.get("round")
    for ref in payment.refs:
        link = TABLE.get_item(Key={"pk": f"ref#{name}#{ref}"}).get("Item")
        if link:
            charge_id = charge_id or link["chargeId"]
            part = part or link.get("part")
            round_ = round_ if round_ is not None else link.get("round")
            break
    round_ = int(round_ or 0)
    if not charge_id:
        print(json.dumps({"webhook": "unknown_charge", "refs": payment.refs}))
        return resp(200, {"ignored": "unknown charge"})

    result = apply_payment(name, payment, charge_id, part, round_)
    if result is None:
        print(json.dumps({"webhook": "unknown_charge", "chargeId": charge_id}))
        return resp(200, {"ignored": "unknown charge"})
    return resp(200, result)


def apply_payment(prov, payment, charge_id, part, round_):
    """Record a payment exactly once. The "already applied" mark and the charge change are written in one
    transaction: if anything fails nothing is saved, the provider gets an error and its retry works.
    Returns None if the charge doesn't exist."""
    for attempt in range(PAYMENT_WRITE_ATTEMPTS):
        charge = TABLE.get_item(Key={"pk": f"charge#{charge_id}"}, ConsistentRead=True).get("Item")
        if not charge:
            return None
        total = charge["paidTotal"] + payment.amount
        status = "PAID" if total >= charge["amount"] else "PARTIAL"
        names = {"#s": "status"}
        values = {
            ":s": status, ":total": total, ":before": charge["paidTotal"], ":round": charge.get("splitRound", 0),
            ":t": [{"transactionId": payment.transaction_id, "amount": payment.amount,
                    "datePaid": payment.date_paid, "round": round_}],
        }
        expr = "SET #s = :s, paidTotal = :total, transactions = list_append(transactions, :t)"
        current = part is not None and round_ == int(charge.get("splitRound", 0))
        parts = charge.get("parts") or []
        idx = next((i for i, p_ in enumerate(parts) if str(p_["part"]) == str(part)), None) if current else None
        if idx is not None and not parts[idx].get("paid"):
            expr += f", parts[{idx}].paid = :yes"
            values[":yes"] = True
        # Payments that don't settle an open share still count (an old request paid after a
        # re-split, the full-order QR paid after splitting…). If the order ends up over-paid,
        # record what to give back and to whom: providers can't refund through the API.
        over = min(payment.amount, total - charge["amount"])
        if over > 0:
            m = payment.metadata
            expr += ", refunds = list_append(if_not_exists(refunds, :empty), :r)"
            values[":empty"] = []
            values[":r"] = [{"transactionId": payment.transaction_id, "amount": over,
                             "clabe": str(m.get("clabe") or ""), "bankCode": str(m.get("bankCode") or ""),
                             "trackingKey": str(m.get("trackingKey") or "")}]
        # Only if the charge is still as we read it (another payment or a new split may have come in).
        same = "paidTotal = :before AND " + (
            "splitRound = :round" if "splitRound" in charge else "attribute_not_exists(splitRound)")
        if "splitRound" not in charge:
            del values[":round"]
        try:
            TABLE.meta.client.transact_write_items(TransactItems=[
                {"Put": {"TableName": TABLE.name,
                         "Item": {"pk": f"tx#{prov}#{payment.transaction_id}", "chargeId": charge_id,
                                  "amount": payment.amount, "ttl": keep_until()},
                         "ConditionExpression": "attribute_not_exists(pk)"}},
                {"Update": {"TableName": TABLE.name, "Key": {"pk": f"charge#{charge_id}"},
                            "UpdateExpression": expr, "ConditionExpression": same,
                            "ExpressionAttributeNames": names, "ExpressionAttributeValues": values}},
            ])
        except TABLE.meta.client.exceptions.TransactionCanceledException as e:
            reasons = [r.get("Code") for r in e.response.get("CancellationReasons", [])]
            if reasons and reasons[0] == "ConditionalCheckFailed":
                return {"duplicate": payment.transaction_id}
            if attempt == PAYMENT_WRITE_ATTEMPTS - 1:
                raise
            time.sleep(0.05 * 2 ** attempt)
            continue
        if over > 0:
            print(json.dumps({"webhook": "overpaid", "chargeId": charge_id, "amount": str(over)}))
        print(json.dumps({"webhook": "applied", "chargeId": charge_id, "status": status,
                          "amount": str(payment.amount)}))
        return {"chargeId": charge_id, "status": status}


def handler(event, _context):
    method = event.get("requestContext", {}).get("http", {}).get("method") or event.get("httpMethod")
    path = event.get("rawPath") or event.get("path") or ""
    try:
        if method == "GET" and path == "/health":
            return health(event)
        if method == "POST" and path == "/charges":
            return create_charge(event)
        if method == "POST" and path.startswith("/charges/") and path.endswith("/renew-parts"):
            return renew_parts(event, path.split("/")[2])
        if method == "POST" and path.startswith("/charges/") and path.endswith("/split"):
            return split_charge(event, path.split("/")[2])
        if method == "GET" and path.startswith("/charges/"):
            return get_charge(event, path.rsplit("/", 1)[1])
        if method == "POST" and path.startswith("/webhooks/"):
            return provider_webhook(event, path.rsplit("/", 1)[1])
        return resp(404, {"error": "route not found"})
    except ProviderError as e:
        print(f"provider error: {e}")
        if e.rejected and e.user_message:
            return resp(400, {"error": e.user_message})
        return resp(502, {"error": str(e)})

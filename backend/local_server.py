"""Local dev backend: the real Lambda handler, with DynamoDB/SSM mocked (moto) and Pey stubbed.

    .venv/bin/python local_server.py          # http://0.0.0.0:8787

Store key: dev-store-key. Simulate a CoDi payment (signed like Pey would):
    curl -X POST localhost:8787/simulate/pay/<chargeId>            # pays the full amount
    curl -X POST localhost:8787/simulate/pay/<chargeId>?part=2     # pays one split part
    curl -X POST "localhost:8787/simulate/pay/<chargeId>?ref=<qrRef>&amount=1"  # pays any QR, e.g. an old one
    curl -X POST localhost:8787/simulate/expire/<chargeId>         # makes its codes expire now
"""

import base64
import hashlib
import hmac
import io
import json
import os
import sys
import time
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlparse

os.environ.setdefault("AWS_DEFAULT_REGION", "us-east-1")
os.environ.setdefault("TABLE_NAME", "charges")

import boto3  # noqa: E402
import qrcode  # noqa: E402
from moto import mock_aws  # noqa: E402

WEBHOOK_SECRET = "whsec_" + base64.b64encode(b"local-dev-secret").decode()
mock = mock_aws()
mock.start()
boto3.client("dynamodb").create_table(
    TableName="charges", BillingMode="PAY_PER_REQUEST",
    KeySchema=[{"AttributeName": "pk", "KeyType": "HASH"}],
    AttributeDefinitions=[{"AttributeName": "pk", "AttributeType": "S"}],
)
for name, value in [("pey-api-key", "fake"), ("pey-webhook-secret", WEBHOOK_SECRET), ("store-key", "dev-store-key")]:
    boto3.client("ssm").put_parameter(Name=f"/codi-checkout/{name}", Value=value, Type="SecureString")

sys.path.insert(0, os.path.join(os.path.dirname(__file__), "lambda"))
import handler  # noqa: E402


def qr_png(text):
    buf = io.BytesIO()
    qrcode.make(text, box_size=8, border=2).save(buf, format="PNG")
    return base64.b64encode(buf.getvalue()).decode()


def fake_pey(self, path, payload):
    print(f"[fake pey] {path} {json.dumps(payload)[:120]}")
    if path == "/codi/pn":
        return {"transactionId": uuid.uuid4().hex[:26].upper(), "codiId": "9" * 20}
    qr_id = uuid.uuid4().hex[:10]
    return {"id": qr_id, "qrString": f"CODI-DEMO-{qr_id}", "qrImage": qr_png(f"CODI-DEMO-{qr_id} ${payload['amount']}")}


import providers.pey  # noqa: E402

providers.pey.PeyProvider._post = fake_pey


def signed(payload):
    body = json.dumps(payload)
    ts, msg_id = str(int(time.time())), "msg_" + uuid.uuid4().hex
    key = base64.b64decode(WEBHOOK_SECRET[len("whsec_"):])
    sig = base64.b64encode(hmac.new(key, f"{msg_id}.{ts}.{body}".encode(), hashlib.sha256).digest()).decode()
    return body, {"webhook-id": msg_id, "webhook-timestamp": ts, "webhook-signature": f"v1,{sig}"}


def simulate_payment(charge_id, part, ref=None, amount=None):
    item = handler.TABLE.get_item(Key={"pk": f"charge#{charge_id}"}).get("Item")
    if not item:
        return 404, {"error": "not found"}
    tx = "SIM" + uuid.uuid4().hex[:20].upper()
    parts = item.get("parts") or []
    if ref:
        payload = {"type": "codi.qr.payment_received", "amount": float(amount or 0), "codiQrId": ref,
                   "transactionId": tx, "metadata": {}}
    elif part:
        p = next((p for p in parts if str(p["part"]) == str(part)), None)
        if not p:
            return 404, {"error": "part not found"}
        if p["kind"] == "push":
            payload = {"type": "codi.pn.payment_received", "amount": float(p["amount"]),
                       "transactionId": p["pushRef"], "metadata": {}}
        else:
            payload = {"type": "codi.qr.payment_received", "amount": float(p["amount"]),
                       "codiQrId": p["qrRef"], "transactionId": tx, "metadata": {}}
    else:
        payload = {"type": "codi.qr.payment_received", "amount": float(item["amount"] - item["paidTotal"]),
                   "codiQrId": item["qrRef"], "transactionId": tx, "metadata": {}}
    payload.update(datePaid=int(time.time()), apiKeyId="LOCAL")
    # what a real Pey notification carries about the payer (fake account)
    payload["metadata"].update(clabe="002180000000000000", bankCode="40002", trackingKey="SIM" + tx[-8:])
    body, headers = signed(payload)
    r = handler.handler({"requestContext": {"http": {"method": "POST"}}, "rawPath": "/webhooks/pey",
                         "headers": headers, "body": body}, None)
    return r["statusCode"], json.loads(r["body"])


class Server(BaseHTTPRequestHandler):
    def _send(self, code, body):
        data = body if isinstance(body, str) else json.dumps(body)
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(data.encode())

    def _dispatch(self, method):
        url = urlparse(self.path)
        if method == "POST" and url.path.startswith("/simulate/expire/"):
            handler.TABLE.update_item(Key={"pk": f"charge#{url.path.rsplit('/', 1)[1]}"},
                                      UpdateExpression="SET expiresAt = :e", ExpressionAttributeValues={":e": 1})
            return self._send(200, {"expired": True})
        if method == "POST" and url.path.startswith("/simulate/pay/"):
            q = parse_qs(url.query)
            return self._send(*simulate_payment(url.path.rsplit("/", 1)[1], q.get("part", [None])[0],
                                                q.get("ref", [None])[0], q.get("amount", [None])[0]))
        length = int(self.headers.get("Content-Length") or 0)
        event = {
            "requestContext": {"http": {"method": method}},
            "rawPath": url.path,
            "headers": dict(self.headers.items()),
            "body": self.rfile.read(length).decode() if length else "",
        }
        r = handler.handler(event, None)
        self._send(r["statusCode"], r["body"])

    def do_GET(self):
        self._dispatch("GET")

    def do_POST(self):
        self._dispatch("POST")


if __name__ == "__main__":
    port = int(os.environ.get("PORT", 8787))
    print(f"Local CoDi backend on http://0.0.0.0:{port}  (store key: dev-store-key)")
    ThreadingHTTPServer(("0.0.0.0", port), Server).serve_forever()

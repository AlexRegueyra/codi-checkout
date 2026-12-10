"""Pey (https://docs.pey.mx): CoDi QR + push, Standard Webhooks signatures.

Secrets: /codi-checkout/pey-api-key, /codi-checkout/pey-webhook-secret.
Pey has no sandbox and no idempotency key: every create call is made exactly once.
"""

import base64
import hashlib
import hmac
import json
import os
import time
import urllib.error
import urllib.request
from decimal import Decimal

from .base import Payment, PaymentProvider, ProviderError

PAYMENT_EVENTS = ("codi.qr.payment_received", "codi.pn.payment_received")


class PeyProvider(PaymentProvider):
    name = "pey"
    base_url = os.environ.get("PEY_BASE_URL", "https://api.pey.mx")

    def is_configured(self):
        try:
            return bool(self.secret("pey-api-key") and self.secret("pey-webhook-secret"))
        except Exception:
            return False

    def _post(self, path, payload):
        req = urllib.request.Request(
            self.base_url + path, data=json.dumps(payload).encode(), method="POST",
            headers={"Authorization": f"Bearer {self.secret('pey-api-key')}",
                     "Content-Type": "application/json"},
        )
        try:
            with urllib.request.urlopen(req, timeout=15) as r:
                return json.loads(r.read())
        except urllib.error.HTTPError as e:
            raw = e.read().decode(errors="replace")[:500]
            try:
                msg = (json.loads(raw).get("error") or {}).get("message")
            except (ValueError, AttributeError):
                msg = None
            raise ProviderError(f"Pey {e.code}: {raw}", user_message=msg,
                                rejected=400 <= e.code < 500 and e.code not in (401, 403, 429)) from None
        except urllib.error.URLError as e:
            raise ProviderError(f"Pey unreachable: {e.reason}") from None

    @staticmethod
    def _common(amount, concept, expires_in, metadata, account):
        body = {"amount": float(amount), "concept": concept[:40],
                "expiration": max(int(expires_in), PeyProvider.min_expiration), "metadata": metadata}
        if account:
            body["bankAccountId"] = account
        return body

    def create_qr(self, amount, concept, expires_in, metadata, account=None):
        r = self._post("/codi/qr", {**self._common(amount, concept, expires_in, metadata, account),
                                    "generateImage": True})
        return {"ref": r["id"], "qrString": r.get("qrString", ""), "qrImage": r.get("qrImage")}

    def create_push(self, amount, phone, concept, expires_in, metadata, account=None):
        r = self._post("/codi/pn", {**self._common(amount, concept, expires_in, metadata, account),
                                    "phoneNumber": phone})
        return {"ref": r["transactionId"]}

    def verify_webhook(self, headers, body):
        """https://www.standardwebhooks.com: HMAC-SHA256 over '{id}.{timestamp}.{body}'."""
        h = {k.lower(): v for k, v in (headers or {}).items()}
        msg_id, ts, sigs = h.get("webhook-id"), h.get("webhook-timestamp"), h.get("webhook-signature")
        if not (msg_id and ts and sigs):
            return False
        try:
            if abs(time.time() - int(ts)) > 300:
                return False
        except ValueError:
            return False
        key = self.secret("pey-webhook-secret")
        key = base64.b64decode(key[len("whsec_"):] if key.startswith("whsec_") else key)
        expected = base64.b64encode(
            hmac.new(key, f"{msg_id}.{ts}.{body}".encode(), hashlib.sha256).digest()).decode()
        return any(hmac.compare_digest(expected, s.split(",", 1)[1])
                   for s in sigs.split() if s.startswith("v1,"))

    def parse_webhook(self, payload):
        if payload.get("type") not in PAYMENT_EVENTS:
            return None
        data = payload.get("data", payload)  # documented payload is flat; tolerate a wrapped one
        meta = data.get("metadata") or {}
        meta = {**meta, **(meta.get("externalMetadata") or {})}  # Pey nests ours here
        refs = [r for r in (data.get("codiQrId"),) if r]
        if payload.get("type") == "codi.pn.payment_received" and data.get("transactionId"):
            refs.append(data["transactionId"])  # push: the payment tx id is the one create_push returned
        return Payment(
            transaction_id=str(data.get("transactionId")),
            amount=Decimal(str(data.get("amount", 0))).quantize(Decimal("0.01")),
            refs=refs, metadata=meta, date_paid=data.get("datePaid"),
        )

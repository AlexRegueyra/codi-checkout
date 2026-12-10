"""Contract every payment provider implements.

The rest of the backend (charges, split payments, idempotency, the WordPress plugin)
only talks to this interface, so switching from Pey to another CoDi/SPEI provider
means writing one module like `pey.py` and setting /codi-checkout/provider.
"""

from dataclasses import dataclass, field
from decimal import Decimal


class ProviderError(RuntimeError):
    """Upstream provider failure (surfaced to the store as HTTP 502).

    rejected=True means the provider refused the request itself (bad phone, bad amount…),
    and user_message is its human-readable reason, safe to show to the customer.
    """

    def __init__(self, message, user_message=None, rejected=False):
        super().__init__(message)
        self.user_message = user_message
        self.rejected = rejected


@dataclass
class Payment:
    """A payment notification, normalized."""
    transaction_id: str
    amount: Decimal
    refs: list = field(default_factory=list)   # provider references to match (QR id, push id…)
    metadata: dict = field(default_factory=dict)  # what we attached when creating the request
    date_paid: int | None = None


class PaymentProvider:
    name = "base"
    min_expiration = 360  # seconds

    def __init__(self, secret):
        """`secret(name)` returns a decrypted value from /codi-checkout/<name>."""
        self.secret = secret

    def is_configured(self) -> bool:
        raise NotImplementedError

    def create_qr(self, amount: Decimal, concept: str, expires_in: int, metadata: dict,
                  account: str | None = None) -> dict:
        """Returns {"ref", "qrString", "qrImage" (base64 PNG or None)}."""
        raise NotImplementedError

    def create_push(self, amount: Decimal, phone: str, concept: str, expires_in: int,
                    metadata: dict, account: str | None = None) -> dict:
        """Sends a payment request to a phone. Returns {"ref"}."""
        raise NotImplementedError

    def verify_webhook(self, headers: dict, body: str) -> bool:
        raise NotImplementedError

    def parse_webhook(self, payload: dict) -> Payment | None:
        """None for events that are not a received payment."""
        raise NotImplementedError

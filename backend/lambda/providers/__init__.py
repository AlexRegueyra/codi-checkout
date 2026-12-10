from .base import Payment, PaymentProvider, ProviderError
from .pey import PeyProvider

# To add a provider: implement PaymentProvider in its own module and register it here.
REGISTRY = {cls.name: cls for cls in (PeyProvider,)}


def get(name, secret):
    try:
        return REGISTRY[name](secret)
    except KeyError:
        raise ProviderError(f"unknown provider '{name}' (available: {', '.join(REGISTRY)})") from None

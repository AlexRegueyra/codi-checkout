#!/usr/bin/env python3
import aws_cdk as cdk

from demo_stack import CodiCheckoutDemoStack
from stack import CodiCheckoutStack

app = cdk.App()
backend = CodiCheckoutStack(app, "CodiCheckout")
CodiCheckoutDemoStack(app, "CodiCheckoutDemo", api_url=backend.api_url)
app.synth()

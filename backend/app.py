#!/usr/bin/env python3
import aws_cdk as cdk

from stack import CodiCheckoutStack

app = cdk.App()
CodiCheckoutStack(app, "CodiCheckout")
app.synth()

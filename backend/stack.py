from aws_cdk import CfnOutput, Duration, RemovalPolicy, Stack
from aws_cdk import aws_apigatewayv2 as apigw
from aws_cdk import aws_apigatewayv2_integrations as integrations
from aws_cdk import aws_dynamodb as dynamodb
from aws_cdk import aws_iam as iam
from aws_cdk import aws_lambda as _lambda
from constructs import Construct

PARAM_PREFIX = "/codi-checkout"


class CodiCheckoutStack(Stack):
    def __init__(self, scope: Construct, construct_id: str, **kwargs) -> None:
        super().__init__(scope, construct_id, **kwargs)

        table = dynamodb.Table(
            self, "Charges",
            partition_key=dynamodb.Attribute(name="pk", type=dynamodb.AttributeType.STRING),
            billing_mode=dynamodb.BillingMode.PAY_PER_REQUEST,
            removal_policy=RemovalPolicy.DESTROY,  # hackathon project: `cdk destroy` cleans everything
        )

        fn = _lambda.Function(
            self, "Api",
            runtime=_lambda.Runtime.PYTHON_3_13,
            handler="handler.handler",
            code=_lambda.Code.from_asset("lambda"),
            timeout=Duration.seconds(20),
            memory_size=256,
            environment={"TABLE_NAME": table.table_name, "PARAM_PREFIX": PARAM_PREFIX},
        )
        table.grant_read_write_data(fn)
        fn.add_to_role_policy(iam.PolicyStatement(
            actions=["ssm:GetParameter"],
            resources=[self.format_arn(
                service="ssm", resource="parameter", resource_name=PARAM_PREFIX.lstrip("/") + "/*"
            )],
        ))

        api = apigw.HttpApi(self, "HttpApi", api_name="codi-checkout")
        integration = integrations.HttpLambdaIntegration("ApiIntegration", fn)
        for method, path in [
            (apigw.HttpMethod.POST, "/charges"),
            (apigw.HttpMethod.GET, "/charges/{id}"),
            (apigw.HttpMethod.POST, "/charges/{id}/split"),
            (apigw.HttpMethod.POST, "/charges/{id}/renew-parts"),
            (apigw.HttpMethod.GET, "/health"),
            (apigw.HttpMethod.POST, "/webhooks/{provider}"),
        ]:
            api.add_routes(path=path, methods=[method], integration=integration)

        self.api_url = api.api_endpoint
        CfnOutput(self, "ApiUrl", value=api.api_endpoint)
        CfnOutput(self, "PeyWebhookUrl", value=f"{api.api_endpoint}/webhooks/pey")  # /webhooks/<provider>

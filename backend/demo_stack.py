"""Optional public demo store: WordPress + WooCommerce + this plugin on one small EC2 instance.

    cdk deploy CodiCheckoutDemo     # prints DemoUrl (HTTPS via Caddy + sslip.io)
    cdk destroy CodiCheckoutDemo    # removes it after judging
"""

from aws_cdk import CfnOutput, Duration, Fn, Stack
from aws_cdk import aws_cloudwatch as cw
from aws_cdk import aws_cloudwatch_actions as cw_actions
from aws_cdk import aws_ec2 as ec2
from aws_cdk import aws_iam as iam
from constructs import Construct

REPO_URL = "https://github.com/AlexRegueyra/codi-checkout.git"
# Pinned on purpose: with "latest", a new Amazon Linux release would make the next deploy replace the
# instance and wipe the store. Update it only when rebuilding the demo on purpose.
DEMO_AMI = {"us-east-2": "ami-0596503922ff21103"}

SERVERS = ["Store", "StoreB", "StoreC"]  # the ones not live are stopped, kept for rollback until judging ends
LIVE_SERVER = "StoreC"


class CodiCheckoutDemoStack(Stack):
    def __init__(self, scope: Construct, construct_id: str, *, api_url: str, **kwargs) -> None:
        super().__init__(scope, construct_id, **kwargs)

        vpc = ec2.Vpc(self, "Vpc", max_azs=1, nat_gateways=0,
                      subnet_configuration=[ec2.SubnetConfiguration(name="public", subnet_type=ec2.SubnetType.PUBLIC)])
        sg = ec2.SecurityGroup(self, "Web", vpc=vpc, description="HTTP/HTTPS for the demo store")
        sg.add_ingress_rule(ec2.Peer.any_ipv4(), ec2.Port.tcp(80))
        sg.add_ingress_rule(ec2.Peer.any_ipv4(), ec2.Port.tcp(443))

        role = iam.Role(self, "Role", assumed_by=iam.ServicePrincipal("ec2.amazonaws.com"),
                        managed_policies=[iam.ManagedPolicy.from_aws_managed_policy_name("AmazonSSMManagedInstanceCore")])
        role.add_to_policy(iam.PolicyStatement(
            actions=["ssm:GetParameter"],
            resources=[self.format_arn(service="ssm", resource="parameter", resource_name="codi-checkout/store-key")]))
        role.add_to_policy(iam.PolicyStatement(
            actions=["ssm:GetParameter", "ssm:PutParameter"],
            resources=[self.format_arn(service="ssm", resource="parameter", resource_name="codi-checkout/demo-credentials")]))

        eip = ec2.CfnEIP(self, "Ip")
        site_host = Fn.join("", ["codi-demo-", Fn.join("-", Fn.split(".", eip.ref)), ".sslip.io"])

        user_data = ec2.UserData.for_linux()
        user_data.add_commands(
            f"export AWS_REGION={self.region} REPO_URL={REPO_URL}",
            Fn.sub("export SITE_HOST=${Host} API_URL=${Api}", {"Host": site_host, "Api": api_url}),
            "curl -fsSL https://raw.githubusercontent.com/AlexRegueyra/codi-checkout/main/deploy/demo/bootstrap.sh -o /root/bootstrap.sh",
            "bash /root/bootstrap.sh",
        )

        # Blue/green: the new server installs itself from GitHub while the old one keeps serving; then
        # the fixed IP moves to LIVE_SERVER and the URL stays the same.
        servers = {name: ec2.Instance(
            self, name, vpc=vpc, security_group=sg, role=role,
            instance_type=ec2.InstanceType("t3.small"),
            machine_image=ec2.MachineImage.generic_linux(DEMO_AMI),
            block_devices=[ec2.BlockDevice(device_name="/dev/xvda",
                                           volume=ec2.BlockDeviceVolume.ebs(20, volume_type=ec2.EbsDeviceVolumeType.GP3))],
            user_data=user_data,
            require_imdsv2=True,
        ) for name in SERVERS}
        instance = servers[LIVE_SERVER]
        ec2.CfnEIPAssociation(self, "IpAssoc", allocation_id=eip.attr_allocation_id, instance_id=instance.instance_id)

        # Self-healing: if AWS hardware fails, move the instance to healthy hardware (same IP, same
        # disk); if the operating system stops responding, reboot it. Docker brings the store back up.
        def status_alarm(name: str, metric: str, action: cw.IAlarmAction) -> None:
            alarm = cw.Alarm(
                self, name,
                metric=cw.Metric(namespace="AWS/EC2", metric_name=metric,
                                 dimensions_map={"InstanceId": instance.instance_id},
                                 statistic="Maximum", period=Duration.minutes(1)),
                threshold=1, evaluation_periods=3,
                comparison_operator=cw.ComparisonOperator.GREATER_THAN_OR_EQUAL_TO_THRESHOLD,
                treat_missing_data=cw.TreatMissingData.NOT_BREACHING)
            alarm.add_alarm_action(action)

        status_alarm("RecoverOnHardwareFailure", "StatusCheckFailed_System",
                     cw_actions.Ec2Action(cw_actions.Ec2InstanceAction.RECOVER))
        status_alarm("RebootWhenUnresponsive", "StatusCheckFailed_Instance",
                     cw_actions.Ec2Action(cw_actions.Ec2InstanceAction.REBOOT))

        CfnOutput(self, "DemoUrl", value=Fn.join("", ["https://", site_host]))
        CfnOutput(self, "InstanceId", value=instance.instance_id)

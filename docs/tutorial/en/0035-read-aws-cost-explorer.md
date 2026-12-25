### Read the AWS costs through Cost Explorer

1. In the AWS IAM console, create a user for GLPI only, attach to it a policy that allows only the
   `ce:GetCostAndUsage` action (the template is shown in the card), then create an access key for it.
   The plugin never changes anything at AWS. With the management account of an AWS organisation, the
   costs of all member accounts are read.
2. **Setup > Plugins > FinOps**, **Cost sources** tab, **AWS accounts (Cost Explorer)** card: **Add
   an AWS account**, give a name, the entity, the access key ID, the secret access key, the number of
   months read and the number of paid calls allowed per read. The keys are encrypted by GLPI and
   never shown again; an empty field keeps the key. **Test the connection** checks the key and its
   right with a single call.
3. **Management > FinOps > Import**, **Read from AWS Cost Explorer** card: click **Read now**. The
   daily unblended costs per AWS account and service come into the costs of the `aws` provider, like
   the CUR file. Only the days that AWS marks final are imported; the next read asks only for the
   days not read yet.
4. AWS bills each call to Cost Explorer 0.01 USD, page of results included: the read message gives
   the number of calls made. A month already imported from a CUR file for the same AWS account is
   left out, so that the same costs are not counted twice.
5. Optional: tick **Read by the scheduled task**, then enable the `awscostexplorer` task in **Setup >
   Automatic actions** (disabled when the plugin is installed). It calls AWS only when a new month
   may be final.

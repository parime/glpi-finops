### Find the idle or oversized virtual machines of Google Cloud

Google points out, free of charge, the virtual machines that are no longer used and those that are too large.
The plugin can read these recommendations. It only reads: it never stops or changes a machine. Reading is
off by default.

1. Prerequisite: a Google Cloud connection already set (chapter "Read the Google Cloud costs in BigQuery").
2. In Google Cloud, choose the **project where the service account was created** and enable the
   **Recommender API** (https://docs.cloud.google.com/recommender/docs/enabling).
3. On **each project to check**, **IAM** menu, give the service account one more role: **Compute
   Recommender Viewer** (`roles/recommender.computeViewer`,
   https://docs.cloud.google.com/iam/docs/roles-permissions/recommender). It is a read-only role. Do not give
   Editor or Admin.
4. **Setup > Plugins > FinOps**, tab **Cost sources**, card **Google Cloud connections (BigQuery)**: open
   **Edit**, tick **Also read the savings recommendations**, then fill in if needed:
   - **Zones to check**: for example `europe-west1-b, europe-west9-a`. Empty: the zones of the machines found
     in the costs of the last 45 days. This needs a **detailed** billing export; with a standard export, enter
     the zones;
   - **Projects to check**: empty, the projects of these machines or, when zones are entered, the project of
     the service account. Changing this list requires pasting the key again.
5. **Management > FinOps > Optimization**, button **Provider recommendations**, then **Read the
   recommendations** on the line of the connection. The follow-up is the same as for AWS and Azure (previous
   chapter): accepted, dismissed with a reason, proposed ticket. The alert on under-used resources takes them
   into account.
6. If the read fails, the message says what to correct, with the project and zone concerned:
   - the service account may not read: do step 3 again on this project;
   - the Recommender API is not enabled: do step 2 again, then wait a few minutes;
   - unknown project or zone: correct how they are written in the settings;
   - number of reads reached: without a support plan, Google allows 100 per day and per organization
     (https://docs.cloud.google.com/recommender/quotas). The plugin makes at least two per zone, and at most 45
     per read, for at most 20 zones. Wait until the next day or shorten the list.
7. Good to know:
   - Google computes these recommendations once a day, over 14 days for an idle machine
     (https://docs.cloud.google.com/compute/docs/instances/idle-vm-recommendations-overview) and over 8 days
     for an oversized one
     (https://docs.cloud.google.com/compute/docs/instances/apply-machine-type-recommendations-for-instances).
     Some machines get none (with GPUs, with local SSDs, managed by GKE);
   - the saving is the one Google estimates, in the currency it gives, brought to 30 days. A stopped machine
     still pays for its disks;
   - the same machine can be proposed for stopping and for resizing: the total only counts the larger of the
     two savings;
   - advice to enlarge a machine is not kept: it is not a saving.

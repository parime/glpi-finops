### Cost the on-premises virtualization (Proxmox VE, Hyper-V, VMware vSphere)

The plugin reads the virtual machines and their allocations (vCPU, memory, disk), then computes their
cost from your prices. It never starts, stops or changes anything.

1. **Setup > Plugins > FinOps**, **Cost sources** tab, **On-premises virtualization** card: add a
   platform with a name, an entity and a **price grid per month** (one vCPU, 1 GB of memory, 1 GB of
   disk). An empty field is a missing price: the machines that need it are reported and get no cost.
   Write 0 for what is free.
   - **Proxmox VE**: an API token with the **PVEAuditor** role (the `pveum` commands are on the screen).
     Virtual machines and LXC containers are read, templates are not.
   - **VMware vSphere** (vCenter 7.0 or later): an account with the predefined role **Read-only**. The
     vCenter API does not say which machines are templates: if the inventory shows some, remove the read
     right of the account on them, or import the CSV file of the PowerCLI command, which leaves them out.
   - **Hyper-V**: no account. A CSV file is imported (step 3).
2. Click **Test the connection**. The login and the secret are encrypted by GLPI and never shown again;
   changing the address requires entering them again. Leave **Accept a self-signed certificate** off if
   you can: installing the authority of the certificate on the GLPI server is safer.
3. **Management > FinOps > Import**, **Read the on-premises virtualization** card:
   - **Read now** for Proxmox VE and vSphere;
   - for Hyper-V, open **PowerShell command that makes the CSV file**, run it on each host as
     administrator, then choose the file and **Import the file**. The cost is that of the day the command
     was run. The memory counted is the startup memory.
4. For a cost **every day**, tick **Read it every day** and enable the automatic action `virtplatforms`
   (**Setup > Automatic actions**, disabled at first). For a CSV file, schedule the command and import one
   file per day.
5. In the inventory, check the machines **without a cost** and the **days without a cost**, then link each
   machine to the computer proposed (same UUID, otherwise same name).
6. If needed, set **prices per host or cluster** (card of step 1): the host comes first, then the cluster,
   then the platform.

**Computation rules**

- Cost of a day = allocations x monthly prices / number of days in the month. One line per machine and per day read.
- A machine powered off, saved or suspended when it is read only costs its disk.
- A day without a reading has no cost: it is listed, never estimated.
- Reading the same day again corrects the amounts without duplicates; a closed month does not change.

**Do not count twice**: the plugin does not add the purchase price of the hosts, so their amortization
belongs in your prices. Leave out the support contracts and the licenses already counted in **Contracts
and licenses**. If a Kubernetes cluster read by OpenCost runs on these machines, keep the choice "only
split them" for it.

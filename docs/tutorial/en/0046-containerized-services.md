### Know the cost of containerized services

You need the **Docker Inventory** plugin (0.33.0 or later), active, and a profile that can read its services. FinOps reads
its tables, writes nothing in them and opens no connection to Portainer, Kubernetes or Proxmox.

1. In Docker Inventory, import the services. Each host is matched with the GLPI computer of the same name. To value the
   oversizing, tick the option that measures usage on the connection.
2. In FinOps, **Resources** tab, link the billed resource of each host to this computer.
3. **Management > FinOps > Costs**, **Containerized services** button: choose a complete month. The page gives the cost
   of each service, its oversized part, then the hosts and what is not reserved on them.
4. Read **Services without a known cost**: the reason says what to fix (host without a cost, unknown size, no
   reservation...).

**Calculation rules**

- Share of a service = processor and memory reservations x running instances / size of the host. Without a reservation,
  its limit is used, as in Docker Inventory.
- Size of the host: the billed one for an on-premises machine, otherwise the processors (cores) and memory of the
  computer in GLPI.
- On-premises machine: processor, memory and disk are separated with the current prices; the disk is not divided. Other
  host, or missing price: half for the processor, half for the memory.
- If the reservations exceed the size of the host, its cost is divided in proportion, and never exceeded.
- A host read by several connections is divided only once.

Example: a host with 4 cores and 16 GB costs 120 € per month. A service that reserves 1 core and 2 GB costs
60 x 1/4 + 60 x 2/16 = 22.50 € on it.

**Good to know**: this cost is already in the imported costs, it is not added to any total. The reservations of the last
inventory are applied to the chosen month. Reducing a reservation only lowers the bill if the host is then reduced. A
Proxmox VE LXC container is a machine with its own cost: it is not listed here.

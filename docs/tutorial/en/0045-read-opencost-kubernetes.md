### Split the cost of a Kubernetes cluster (OpenCost)

[OpenCost](https://opencost.io) is a free tool installed in the cluster. It computes what each
namespace and workload costs. The plugin only reads its
[`/allocation` API](https://opencost.io/docs/integrations/api); it never writes to the cluster.

1. Publish the OpenCost API (port 9003) over **https**, behind an ingress or a reverse proxy, because
   OpenCost has neither HTTPS nor a password. Limit the access to the GLPI server, or ask for a
   "Bearer" token in the proxy.
2. **Setup > Plugins > FinOps**, **Cost sources** tab, **Kubernetes clusters (OpenCost)** card:
   **Add a Kubernetes cluster**. Give a name, the entity that already receives the cost of the nodes,
   the address, the token if needed, and the **currency of OpenCost** (the one of its price settings:
   OpenCost does not send it).
3. Answer **How is this cluster billed?** so that the same cost is never counted twice:
   - **Its nodes are already in the imported costs** (default choice): the cost of the nodes, from AWS,
     Azure, OVHcloud, Sangfor or a file, is split between the namespaces. No total changes. In **Costs
     that pay for the nodes**, choose the provider, account, service or tag (`key=value`) to split.
     Without it, only the estimate is shown.
   - **It is billed nowhere else** (your own servers, for example): its costs are added to the totals,
     once each month is over.
4. **Management > FinOps > Import**, **Read from OpenCost (Kubernetes)** card: **Read now**. Only
   finished days (UTC) are read, once each: reading again creates no duplicate.
5. The page of the cluster shows, per namespace and workload, the cost according to OpenCost and the
   share of the billed cost. **Idle capacity** (paid, but used by no workload) has its own line; a
   setting shares it between the namespaces.
6. **Application in GLPI** column: an application with the same name as the namespace is proposed (the
   Docker Inventory plugin creates one per namespace). Click **Link**. The FinOps tab of the
   application then shows its share of the cluster.
7. **Management > FinOps > Allocation**: the **Tag** axis with the key `namespace` shows the cost of the
   nodes split between the namespaces.

Prometheus only keeps 15 days by default. To lose no day, tick **Scheduled read** and enable the
**opencostallocation** automatic action (Setup > Automatic actions).

Good to know:

- A failed read keeps the days already read; the next one continues from there.
- Changing the answer of step 3 computes the months that are not closed again. A closed month no longer
  changes.
- Deleting a cluster keeps the cost lines already added to the totals. Before adding it again, delete
  its imports in **Management > FinOps > Import**, otherwise its costs would count twice.

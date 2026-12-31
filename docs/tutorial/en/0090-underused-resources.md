### Find the under-used resources (zombie VMs)

1. **Setup > Plugins > FinOps**, **General** tab: **Low CPU threshold** (5 %), **Observation
   window** (14 days) and **Estimated saving of a smaller size** (50 % of the monthly cost) tune the
   findings.
2. The plugin only reads costs: it only finds what the imported data shows. The Sangfor SCP reading
   gives the power state of the VMs on its own (`power`). A CSV file can add, in its `tags` column,
   the state (`power=off`), the attachment of a disk or an IP address (`attached=no`), the consumed
   quantity (`usage=0`) or the average CPU usage of the day in % (`cpu_avg=1.5`). Example
   (fictitious data), dated from the last days:

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-11-01,demo-cloud,demo-account,Compute,forgotten-vm,3,EUR,power=off;owner=jdoe
   2026-11-01,demo-cloud,demo-account,Block storage,free-disk,1,EUR,attached=no
   2026-11-01,demo-cloud,demo-account,Compute,quiet-vm,4,EUR,cpu_avg=1.5
   ```

3. **Management > FinOps > Optimization**: the cards give the **Findings to review**, the
   **Estimated monthly saving** and the **Justified findings**. The **What your data can measure**
   block, to open below the list, tells, for each finding (stopped but still billed, unattached disk, reserved IP address not
   in use, billed without usage, low CPU usage), how many resources carry the data, or **Not
   measurable: no data**; it also lists what the current sources never measure (memory, network,
   CPU of the Sangfor VMs, state of the OVHcloud resources).
4. Each line gives the resource (link to its page), the evidence of the finding, the **monthly
   cost** (last known month), the **estimated saving** and the proposed action. The plugin never
   stops or deletes anything.
5. **Create a ticket** creates, on this click only, a prefilled ticket in the entity of the
   resource, with the owner (`owner` tag) as observer, and opens it to be completed. The ticket gets
   a **FinOps optimization** tab that leads back to the resource; while it is open, the line offers
   **Open the ticket** instead of creating a second one.
6. A resource kept on purpose (standby machine, archive): **Mark as justified**, with the reason and
   a **Review date**. The finding moves to **Justified findings** until that date, then comes back
   in the list with the **Review due** badge. **Remove the justification** puts it back to review at
   once.
7. **Be alerted**: **Setup > Plugins > FinOps**, **General** tab, **Alert on new under-used resources**
   (off by default). At most one notification per entity and per day, with the new findings and the AWS,
   Azure and Google Cloud recommendations to review on an existing resource. Each finding is reported once. Recipients and
   template: **Setup > Notifications**, "FinOps - Under-used resources".

### Fill in or group the tags with your own rules

When the tags of the provider are missing or written in several ways (`prod`, `PRD`, `Production`), a
**virtual tag** gives the right value in the plugin. Nothing changes at the provider, nor in the imported
costs.

1. **Management > FinOps > Allocation**, button **Virtual tags**, then **New virtual tag**. This needs the
   **Link resources to assets, manage budgets** right.
2. **Tag name**: for example `environment`. With the name of a provider tag, it replaces that tag in the
   plugin. With the name of the cost center tag (`cost-center`), it sets the cost center.
3. **Rules, in order**: choose a field (provider, account, service, region, resource, provider tag, or
   name, group and location of the linked asset), a comparison, then the value. Example: **Provider tag**
   `env` **is one of** `prod; PRD; production`, then assign `Production`. The first rule that fits wins;
   change its **Order** number to move it.
4. **When no rule fits**: leave the cost **unallocated** (proposed choice), keep the provider tag of the
   same name, or use a default value.
5. **Preview, without saving**: for the chosen months, the table gives the lines and the amount taken by
   each rule, then what stays unallocated. The total is always the one of the imported costs.
6. **Save**. The link **Show the costs allocated by this tag** opens the allocation.

The virtual tag then works like any other tag: allocation and chargeback statements, budgets, accounting
export, cost center of the support costs. The **Resources** page says how many resources it completes for
the mandatory tags.

Good to know:

- The tag acts in its entity and, if you ask for it, in the child entities. A child entity can have its
  own tag with the same name: it wins there.
- **A closed month keeps its figures**: its rules are kept when it is closed. A month closed before the tag
  was created keeps the provider tags. Reopening the month applies the current rules.
- The region is read from the files imported from this version on (CSV with a `region` column, FOCUS, AWS,
  Azure). Costs already imported have no region and are not modified.

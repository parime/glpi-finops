### Bill a trip, handle tickets outside any contract and write the costs in the tickets

1. **Management > FinOps > Costs > Support costs > Time spent by customer**, choose the customer and the
   month. In **Flat fees of the month**, open **Add a flat fee**: date, type (travel, setup, other),
   description, amount and, if needed, the ticket number. The fee is added to the amount to bill, to the
   **PDF with rates and amounts** and to the accounting export of the statement. Once the month is closed it
   no longer changes: reopen the month to correct it.
2. **Tickets outside any contract** button on the same page: the tickets whose time is covered by no time
   credit, with the reason (no linked contract, or a contract without a credit on these dates) and the
   credits that could apply. Link the ticket to the right contract (**Contracts** tab of the ticket), add a
   credit to the contract, or bill the time separately.
3. To find the counted time in the **Costs** tab of the tickets: configuration page of the plugin, **Support**
   tab, tick **Write ticket costs from the time credits** (off by default). Then open a credit: the **Ticket
   costs in GLPI** card tells what will be added, updated or removed, and **Write the costs in the tickets**
   does it. Running it again after a change updates the costs, without duplicates.

A cost entered or changed by hand is never touched. A ticket that already has such a cost with a duration is
left as it is, so that its time is not counted twice. You need the GLPI rights on the tickets and their costs.
Remove the costs before deleting a credit or uninstalling the plugin: otherwise they stay in the tickets and
are then treated as entered by hand.

A credit set on the contract of a parent entity does not apply by itself to the child entities: a ticket of a
child entity uses it only if it is linked to that contract. To give a child entity its own hours, create a
contract and a credit in it.

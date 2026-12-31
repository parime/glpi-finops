### Add to GLPI the billed machines it does not know

1. **Management > FinOps > Resources**, **Machines missing from GLPI** button. The page lists the virtual
   machines seen in the costs of the last 45 days with no linked asset and no asset that looks like them.
   When an asset looks like them, they are still to be linked from the Resources page.
2. A machine is recognized by the identifier format of its provider: AWS EC2, Azure, Google Cloud,
   OVHcloud, OUTSCALE, Sangfor, Proxmox VE, Hyper-V and vSphere. A reading that only gives costs per service
   (AWS Cost Explorer) or per project (Scaleway) names no machine: import the detailed export (CUR for AWS).
3. Check the machines to add, choose their status and type, then **Create the checked computers**. Each
   computer is created in the entity of its resource and linked to its costs (**FinOps** tab). The update
   right of the plugin and the right to create a computer are required.
4. If the GLPI agent inventories the same machine later, the import rules of GLPI decide whether it
   completes this computer or creates another one.

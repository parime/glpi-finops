### Ajouter au parc les machines facturées qui en sont absentes

1. **Gestion > FinOps > Ressources**, bouton **Machines absentes de GLPI**. La page liste les machines
   virtuelles vues dans les coûts des 45 derniers jours, sans actif rattaché et sans actif ressemblant.
   Si un actif leur ressemble, elles restent à rattacher depuis la page Ressources.
2. Une machine est reconnue par le format d'identifiant de son fournisseur : AWS EC2, Azure, Google Cloud,
   OVHcloud, OUTSCALE, Sangfor, Proxmox VE, Hyper-V et vSphere. Une lecture qui ne donne que des coûts par service
   (AWS Cost Explorer) ou par projet (Scaleway) ne nomme aucune machine : importer l'export détaillé (CUR
   pour AWS).
3. Cocher les machines à ajouter, choisir leur statut et leur type, puis **Créer les ordinateurs cochés**.
   Chaque ordinateur est créé dans l'entité de sa ressource et rattaché à ses coûts (onglet **FinOps** de
   sa fiche). Il faut le droit de modification du plugin et le droit de créer un ordinateur.
4. Si l'agent GLPI inventorie plus tard la même machine, ce sont les règles d'import de GLPI qui décident
   de compléter cet ordinateur ou d'en créer un autre.

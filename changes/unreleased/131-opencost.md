### Added

- **Coûts Kubernetes par namespace et charge de travail** (issue #131), lus dans
  [OpenCost](https://opencost.io/docs/integrations/api), un outil gratuit installé dans le cluster.
  Réglage dans **Configuration > Sources de coûts**, lecture dans **Gestion > FinOps > Import**.
- **Jamais deux fois le même coût** : par défaut, le coût déjà importé des nœuds est réparti entre les
  namespaces et aucun total ne change. Les coûts d'OpenCost ne s'ajoutent aux totaux que si
  l'administrateur indique que le cluster n'est facturé nulle part ailleurs.
- La **capacité inutilisée** du cluster est affichée à part, et chaque namespace peut être rattaché à
  l'application GLPI du même nom.
- Action automatique **opencostallocation**, une fois par jour, désactivée par défaut.

### Added

- **Coût des applications** (issue #16) : un onglet **Coût** sur chaque application de GLPI additionne les
  coûts importés de ses éléments, ses conteneurs, ses contrats et ses licences, par nature et par mois, sur
  les 12 derniers mois terminés. **Gestion > FinOps > Coûts > Coût des applications** donne le total de
  chacune, une table par monnaie.
  - Chaque coût n'est compté qu'une fois : ce que partagent plusieurs éléments ou applications est divisé en
    parts égales entre eux. Une licence couverte par son contrat, un contrat dont la facture est déjà importée
    ou un nœud Kubernetes dont le coût est réparti ne s'ajoutent pas une seconde fois.
  - Un élément sans coût connu est signalé, jamais compté à zéro sans le dire. Le total indique s'il est
    partiel pour la personne qui le regarde.
  - Si GRC Manager est actif, les processus métier qui dépendent de l'application s'affichent à côté.

### Changed

- `CostApi::forItems()` lit les éléments demandés en une seule fois : mêmes résultats, moins de requêtes
  (issue #16).

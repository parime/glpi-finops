### Added

- **Total converti dans une devise de référence** (issue #25) : avec une devise choisie dans la configuration
  du plugin et des taux mensuels saisis ou importés en CSV (**Gestion > FinOps > Import**), les pages **Coûts**,
  **Contrats et licences** et **Coût des applications** affichent un total converti à côté des montants
  d'origine, avec les taux utilisés et leur mois.
  - Sans devise de référence, rien ne change : deux devises ne s'additionnent jamais.
  - Un taux manquant n'est jamais remplacé par celui d'un autre mois : le montant n'est pas converti et le
    total est marqué partiel.
  - Les taux d'un mois clos ne changent plus tant que le mois n'est pas rouvert.
  - Rien n'est cherché sur Internet.

### Fixed

- Sur GLPI 12, les encadrés d'aide des sources de coûts (AWS, Azure, OVHcloud, Scaleway, Sangfor SCP et IA)
  ne s'affichent plus en colonnes étroites.

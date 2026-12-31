### Added

- **Source OUTSCALE** (issue #28) : consommation mensuelle d'un compte OUTSCALE par ressource, lue par l'action
  `ReadConsumptionAccount`, en lecture seule.
  - **Réglages** : Configuration > Plugins > FinOps, onglet Sources de coûts, carte Comptes OUTSCALE. Région choisie
    dans la liste officielle, clés chiffrées et jamais réaffichées, test de connexion, comptes liés en option.
  - **Lecture** : Gestion > FinOps > Import, carte Lire depuis OUTSCALE, sur clic. Le mois en cours est corrigé à
    chaque lecture, sans doublon ; un mois clos ne change jamais.
  - Seuls les prix donnés par OUTSCALE sont importés : une ligne sans prix est signalée, jamais estimée. Sans
    monnaie, rien n'est importé.
  - Construite d'après la documentation officielle, pas encore essayée avec un vrai compte.

### Changed

- Les formulaires et la carte de lecture de Scaleway partagent leur code avec ceux d'OUTSCALE, sans changement
  visible.

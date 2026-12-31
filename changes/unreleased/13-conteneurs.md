### Added

- **Coût des services conteneurisés** (issue #13), avec le plugin Inventaire Docker 0.33.0 ou plus : **Gestion >
  FinOps > Coûts**, bouton **Services conteneurisés**, et lien depuis la ressource ou l'ordinateur d'un hôte. Le coût
  d'un hôte (Swarm, Kubernetes, Docker autonome) est réparti selon ce que chaque service réserve, rapporté à la taille
  de l'hôte. Ce coût est déjà dans les coûts importés : aucun total ne change. Aucun réglage, lecture seule.
  - **Surdimensionnement en devise** : pour les services que l'Inventaire Docker juge surdimensionnés, coût de ce
    qu'ils réservent au-delà de la plus haute consommation mesurée.
  - **Hôtes** : coût réparti, non réservé, disque et jours sans coût. Une machine sur site est séparée entre
    processeur, mémoire et disque d'après ses prix.
  - **Environnements** : une recette qui réserve plus que la production est signalée.
  - Hôte non rattaché, sans coût ou de taille inconnue, service sans réservation : signalés, jamais estimés.

### Changed

- Contrôles communs de l'intégration continue en version 1.20.0 (glpi-plugin-security).

### Fixed

- Sous GLPI 12, le nom du responsable d'un budget, d'une étiquette ou d'un forfait mène de nouveau à la fiche de son
  compte pour les personnes autorisées, sans attendre la ressaisie du mot de passe (la fiche la demande toujours).

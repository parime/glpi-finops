### Added

- **Empreinte carbone à côté des coûts** (issue #21), en kg CO2e : **Gestion > FinOps > Coûts**, bouton **Carbone**, par
  mois, fournisseur, service, région ou application, avec export CSV. Désactivée par défaut : **Configuration > Plugins >
  FinOps**, onglet **Général**.
  - **Chiffres des fournisseurs** : import des fichiers d'AWS (Data Exports), d'Azure (Carbon optimization, rapport par
    ressource) et de Google Cloud (Carbon Footprint). Aperçu avant import, correction sans doublon, mois clos inchangés.
    Selon le fournisseur, chiffre fondé sur le marché ou sur le lieu, scopes 1, 2 et 3.
  - **Estimation facultative** quand le fournisseur ne donne rien : montant dépensé x facteur d'émission. Le plugin
    fournit un facteur public de l'agence américaine de l'environnement (EPA), et accepte votre propre jeu de facteurs,
    daté et versionné. Un mois clos garde le jeu de sa clôture.
  - Une estimation porte toujours son étiquette, sa méthode et sa source ; elle n'est jamais additionnée aux chiffres
    des fournisseurs. La part des coûts sans donnée carbone est toujours affichée, avec sa raison.

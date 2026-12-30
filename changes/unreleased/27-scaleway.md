### Added

- **Consommation Scaleway** (issue #27). Nouvelle source en lecture seule par l'API Billing : la
  consommation mensuelle arrive par projet et catégorie de produit, dans la monnaie de Scaleway. Rien
  n'est lu sans un clic sur **Lire maintenant**. La clé d'API n'a besoin que du droit
  `BillingReadOnly` ; sa clé secrète est chiffrée par GLPI, jamais réaffichée, et à ressaisir si
  l'organisation change. Relire ne crée pas de doublon et corrige le mois en cours ; un mois clos ne
  change jamais. Scaleway ne donne ni détail par jour ni remises par projet : l'écran le dit, et ces
  cumuls mensuels sont écartés de la détection d'anomalies.

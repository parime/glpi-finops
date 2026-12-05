### Added

- **Showback et chargeback** (issue #7) : Gestion > FinOps > Répartition. Le showback répartit les
  coûts importés d'une période de mois choisie par entité GLPI, centre de coût (étiquette
  `cost-center`, réglable), étiquette au choix (`app`, `team`...), service, fournisseur ou compte,
  avec la part de chacun et une ligne **Non affecté** toujours visible (coûts qui ne portent pas la
  valeur). Un relevé par devise, jamais d'addition entre devises ; export CSV (formules neutralisées).
- Règles de refacturation (chargeback) : destinataires (mêmes axes), coûts partagés (les coûts non
  affectés, plus en option ceux d'un fournisseur, compte, service, centre de coût ou d'une étiquette
  `clé=valeur`, comme les portées des budgets) et clé de répartition : directe (les coûts partagés
  restent non affectés), au prorata des coûts directs, à parts égales ou clé manuelle en
  pourcentages (le reste sous 100 % reste visible comme non affecté). Relevé par destinataire (coûts
  directs, part des coûts partagés, total) et export CSV. Aucune écriture comptable ni aucun montant
  écrit dans GLPI. Droits : lecture et export avec le droit de lecture du plugin, création et
  modification des règles avec le droit de modification, suppression avec le droit de purge ;
  coûts et règles limités aux entités de la session (règles récursives comprises).
- Configuration > Plugins > FinOps, onglet Général : **Clé de répartition par défaut** proposée à
  la création d'une règle.

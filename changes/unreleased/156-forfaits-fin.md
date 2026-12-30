### Added

- **Coûts de ticket écrits à partir des forfaits de temps** (issue #156), désactivés par défaut
  (onglet **Support** de la configuration du plugin). Un bouton de la fiche du forfait écrit le temps décompté
  dans l'onglet **Coûts** des tickets : un coût par mois et par tarif, mis à jour sans doublon à chaque
  nouvelle écriture, et retirable. Un coût saisi ou modifié à la main n'est jamais touché, et un ticket qui
  porte déjà un tel coût avec une durée est laissé tel quel. La répartition ne compte pas ces coûts une
  seconde fois quand le contrat du forfait est déjà compté.
- **Frais forfaitaires** (issue #156) : déplacement, mise en route ou autre montant daté, saisi dans
  **Coûts > Temps passé par client**. Ils s'ajoutent au montant à facturer, au relevé PDF avec montants et
  à l'export comptable du relevé, et ne changent plus une fois le mois clos.
- **Tickets hors contrat** (issue #156), dans **Coûts > Coûts du support** : les tickets dont le temps n'est
  couvert par aucun forfait, avec la raison, les heures et les forfaits qui pourraient convenir. Export CSV.

### Changed

- La fiche d'un forfait, l'onglet du contrat et le relevé disent clairement qu'un forfait posé sur le contrat
  d'une entité parente ne vaut pas de lui-même pour les entités filles (issue #156).

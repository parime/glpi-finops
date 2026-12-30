### Added

- **Coûts Google Cloud** (issue #5), désactivés tant qu'aucune connexion n'est réglée. L'export de facturation
  standard ou détaillé est lu dans BigQuery avec un compte de service en lecture seule (**Configuration >
  Plugins > FinOps**, onglet **Sources de coûts**), ou déposé en CSV à partir de la requête donnée sur la page
  d'import. Crédits, remises, taxes et ajustements compris, dans le mois de leur facture.
- **Volume lu dans BigQuery maîtrisé** (issue #5) : il est estimé gratuitement avant toute lecture, et une
  requête qui dépasserait le plafond réglé (10 Gio au départ) est refusée avant d'être facturée.
- Les **lignes tardives** de Google corrigent les montants déjà importés, sans doublon ni changement d'un mois
  clos (issue #5) ; l'aperçu d'un fichier annonce ces corrections et leur montant.

### Changed

- **Montants et mois lisibles** : les montants suivent le format de nombre choisi dans les préférences GLPI, et les
  mois s'écrivent en clair (« décembre 2026 ») dans la langue de la personne. Les exports, les PDF, les tickets et les
  notifications gardent leur écriture actuelle.
- **Import de fichiers** : les noms de colonnes français usuels sont acceptés, avec ou sans accent (« Fournisseur »,
  « Montant », « Devise »). Un nom anglais l'emporte toujours : les fichiers déjà importés se lisent comme avant. Un
  fichier où rien ne permet de choisir le coût, la date, le fournisseur ou la devise (« Coût » à côté de « Montant »)
  est refusé, avec un message qui nomme les colonnes.
- **Réception d'une commande** : la quantité qui reste à recevoir est proposée ; rien n'est enregistré avant validation.
- **Coûts** : les sous-pages sont réunies en trois groupes, « Suivre les coûts », « Coûts par usage » et « Fournisseurs
  et environnement ». En lecture seule, l'aide n'invite plus à importer.
- **Budgets et coûts unitaires** : le formulaire montre d'abord l'indispensable, le reste est dans « Autres réglages ».
  Les fournisseurs, comptes, centres de coût et étiquettes connus sont proposés, et une autre valeur reste acceptée.

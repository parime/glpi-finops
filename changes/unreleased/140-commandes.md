### Added

- **Commandes imputées aux budgets** (issue #140), désactivées par défaut : **Configuration > Plugins > FinOps >
  Commandes et estimations**, puis **Gestion > FinOps > Budgets > Commandes**.
  - **Commande** : fournisseur GLPI, lignes (quantité, prix unitaire, taxe), budget GLPI ou budget FinOps visé, devis et
    factures joints par l'onglet Documents, statuts de brouillon à soldée, historique GLPI.
  - **Réceptions** par ligne et par quantité. Les ordinateurs, écrans et autres matériels reçus peuvent être créés dans
    GLPI, seulement sur confirmation et avec le droit GLPI de créer ce type ; leur onglet Gestion est rempli.
  - **Factures** rapprochées de la commande, avec l'écart entre facturé et commandé.
  - **Budget** : montant initial, réalisé, engagé et disponible, sur la commande, dans la liste et dans l'onglet FinOps
    du budget GLPI. Un montant commandé puis facturé, ou un matériel issu d'une commande, n'est compté qu'une fois.
  - **Alerte « Budget dépassé par les commandes »** pour les budgets FinOps, par les notifications GLPI.
  - **Demande d'achat** facultative : un ticket GLPI avec sa validation native ; la commande n'est approuvable qu'une
    fois la demande accordée, dans la limite du montant accordé. Un réglage la rend obligatoire.
  - **Export CSV** des commandes, des lignes et des factures, au format de l'export comptable.
  - Une autre devise n'est convertie qu'avec les taux de change saisis ; un mois clos n'accepte plus de facture.

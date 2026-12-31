### Suivre les commandes et ce qui reste vraiment sur un budget

Les données de cet exemple sont fictives. Il faut un fournisseur (Gestion > Fournisseurs) et un budget de
Gestion > Budgets avec un montant et des dates, par exemple « Informatique » à 10 000 EUR pour l'année.

1. **Configuration > Plugins > FinOps**, onglet **Achats** : activer **Utiliser les
   commandes**, choisir les **Montants comparés aux budgets** (hors taxes ou toutes taxes comprises, comme pour vos budgets) et
   enregistrer.
2. **Gestion > FinOps > Budgets**, bouton **Commandes**, puis **Nouvelle commande** : ce qui est commandé,
   le numéro du bon de commande, le fournisseur et le **Budget imputé**. **Créer le brouillon**.
3. Sous **Lignes de commande**, ajouter « Portable 14 pouces », type de matériel **Ordinateur**, quantité 5,
   prix unitaire 1000, taxe 20, puis **Ajouter la ligne**. L'encadré **Budget** annonce ce qui restera une
   fois la commande approuvée. Le devis se joint dans l'onglet **Documents**.
4. Facultatif : **Créer la demande d'achat (ticket)** ouvre un ticket GLPI. Choisir l'approbateur dans
   l'onglet Validations de ce ticket ; la commande devient approuvable quand la demande est accordée.
5. **Approuver la commande** : 5 000 EUR passent en **Montant engagé** et le **Disponible** du budget baisse
   d'autant. Rien n'est envoyé au fournisseur ; **Marquer comme envoyée au fournisseur** note l'envoi.
6. À la livraison, onglet **Réceptions** : **Dans cette livraison** propose déjà la quantité qui reste
   à recevoir ; mettre 2, saisir le numéro du bon de livraison, puis **Enregistrer la réception**. GLPI propose alors de créer les 2 fiches d'ordinateur :
   vérifier le nom, coller les numéros de série, **Créer les fiches**. Le fournisseur, le prix et le numéro de
   commande sont copiés dans leur onglet Gestion.
7. À la facture, onglet **Factures** : numéro, date et montants. L'écran compare le commandé, le reçu et le
   facturé. Le montant facturé quitte l'engagé et rejoint le **Réalisé** : il n'est jamais compté deux fois.
8. Quand plus rien n'est attendu, **Solder la commande** : ce qui n'est pas facturé est rendu au budget.
9. La liste **Commandes** se filtre (brouillons, en cours, livraisons en retard) et s'exporte en CSV :
   commandes, lignes ou factures. L'onglet **FinOps** du budget GLPI et l'onglet **Commandes** du
   fournisseur montrent les mêmes commandes.

Pour un achat cloud dont FinOps importe déjà les coûts, activer **Déjà dans les coûts importés** sur la
commande : elle est suivie, mais n'est pas comptée une seconde fois. Un budget FinOps dépassé par le total
du réalisé et de l'engagé déclenche l'alerte **Budget dépassé par les commandes** (Configuration >
Notifications).

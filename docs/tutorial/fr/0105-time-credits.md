### Suivre un forfait de temps sur un contrat

1. **Gestion > Contrats**, ouvrir le contrat du client (par exemple « Support Démo SA 2027 »), onglet
   **Forfaits de temps**, **Ajouter une période de crédit** : premier et dernier jour, unité (heures
   ou jours, avec le nombre d'heures d'une journée), quantité achetée (`0,5` pour une demi-journée),
   arrondi de chaque tâche, report du reliquat de la période précédente, seuils d'alerte (80 % et
   100 % par défaut), responsable du forfait et tarif horaire facultatif.
2. Lier les tickets du client au contrat (onglet **Contrats** du ticket). Le technicien saisit ses
   tâches avec leur durée, comme d'habitude : rien d'autre à faire.
3. Le ticket reçoit un onglet **Forfaits de temps** : solde du forfait, temps décompté sur ce ticket,
   liste des tâches. Un forfait presque ou totalement épuisé y est signalé. **Ne pas décompter**
   retire une tâche du décompte (garantie, geste commercial) avec un motif ; la tâche reste dans GLPI.
4. **Gestion > FinOps > Budgets**, bouton **Forfaits de temps** : tous les forfaits, filtres **À
   surveiller** et **En dépassement**. La fiche d'un forfait donne le **relevé** de la période ou d'un
   mois et l'**export CSV** à transmettre au client.
5. Les alertes partent par les notifications GLPI (modèle « FinOps - Time credit alert », cibles
   **Administrateur** et **Responsable du forfait**) pour les forfaits dont la case **Envoyer la
   notification GLPI** est cochée. La tâche automatique **timecreditalerts** vérifie chaque jour ;
   **Vérifier maintenant** fait de même tout de suite.

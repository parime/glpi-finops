### Facturer un forfait par catégorie, remettre un relevé et ouvrir la vue client

1. **Gestion > FinOps > Budgets**, bouton **Forfaits de temps**, ouvrir un forfait. Dans **Tarifs par
   catégorie de tâche**, choisir une catégorie (vide : toutes celles qui n'ont pas de tarif propre), le
   tarif horaire et son premier jour. Pour une hausse, ajouter un nouveau tarif avec sa date : les tâches
   plus anciennes gardent l'ancien. La valeur du temps consommé s'affiche par tarif ; le montant est
   arrondi au centième pour chaque tarif, sur le total de ses heures.
2. **Gestion > FinOps > Coûts > Coûts du support > Temps passé par client** : choisir le client et le
   mois. **Forfaits de temps à la fin du mois** donne le crédit, le temps consommé et le reste de chaque
   forfait. **Clore le mois** garde ces chiffres avec les lignes.
3. **Relevé client (PDF)** produit un document par client, sans nom de technicien ni montant ; **PDF avec
   tarifs et montants** les ajoute. Un mois non clos est marqué « Provisoire ». Il faut le droit de voir
   tous les tickets et les tâches privées, pour qu'aucune tâche ne manque.
4. Pour que les clients suivent eux-mêmes leur solde : **Administration > Profils**, ouvrir le profil de
   vos clients (interface simplifiée), onglet **FinOps**, cocher **Lecture** sur la ligne **Vue client des
   forfaits de temps**. À leur prochaine connexion, ils trouvent **Plugins > FinOps** dans leur menu.

La vue client montre les forfaits de l'entité active, le nom donné à chaque forfait, et le détail des seuls
tickets et tâches que la personne peut lire dans GLPI ; le temps des autres tâches est donné en un total.
Elle ne montre jamais de tarif, de montant, de commentaire ni de motif de tâche non décomptée. Un forfait
posé sur un contrat de l'entité parente n'y figure pas, car son solde est partagé entre plusieurs clients.

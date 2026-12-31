### Suivre un budget et être prévenu avant le dépassement

1. **Configuration > Plugins > FinOps**, onglet **Général** : les champs **Seuil d'alerte par défaut**
   (80 %) et **Seuil de dépassement par défaut** (100 %) sont proposés à chaque nouveau budget ;
   **Étiquette du centre de coût** (`cost-center`) sert aux budgets par centre de coût.
2. Importer un fichier de coûts (données fictives) daté du mois en cours, par exemple dix jours à
   10 EUR :

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-11-01,ovhcloud,projet-demo,Public Cloud,vm-web-01,10,EUR,cost-center=MKT;env=prod
   2026-11-02,ovhcloud,projet-demo,Public Cloud,vm-web-01,10,EUR,cost-center=MKT;env=prod
   ```

3. **Gestion > FinOps > Budgets**, **Nouveau budget** : nom, montant et devise, **Période** (mensuel,
   trimestriel, annuel) et **Portée** (toute l'entité, un fournisseur, un compte, un centre de coût ou
   une étiquette `clé=valeur`). La **Valeur de la portée** (`ovhcloud`, `projet-demo`, `MKT` ou
   `env=prod`) se choisit parmi celles des coûts importés ; une autre peut être écrite.
   Le bloc **Autres réglages** contient l'entité, les seuils, le **Responsable du budget**, qui reçoit
   les alertes, et un **Budget GLPI** facultatif, qui relie ce suivi à l'enveloppe de Gestion > Budgets, qui gagne un onglet FinOps.
4. La liste donne, pour la période en cours, le **consommé**, la **projection** de fin de période (le
   rythme journalier observé étendu à toute la période) et le **statut** : dans le budget, en
   risque (projection au-dessus du budget), seuil d'alerte atteint, dépassé. Les cartes **Budgets
   dépassés** et **Budgets en risque** filtrent la liste ; la page Coûts les reprend.
5. Les alertes partent par les notifications GLPI : **Configuration > Notifications**, modèle
   « FinOps - Budget alert » et trois notifications (seuil atteint, dépassé, projection au-dessus),
   cibles **Administrateur** et **Responsable du budget**. La tâche automatique **budgetalerts**
   (Configuration > Actions automatiques) vérifie chaque jour ; **Vérifier maintenant** fait de même
   tout de suite. Une alerte n'est envoyée qu'une fois par budget, par période et par niveau ;
   l'**Historique des alertes** de la fiche du budget les garde.
6. Pour traiter un dépassement, ouvrir la fiche du budget : le bouton **Créer un ticket** (budget
   dépassé, au seuil d'alerte ou en risque) ou celui d'une ligne de l'**Historique des alertes** crée
   un ticket prérempli (période, montant, consommé, projection, lien vers le budget) et l'ouvre pour
   le compléter. Rien n'est créé sans ce clic. La section **Tickets de ce budget** les liste et le
   ticket reçoit un onglet **FinOps** qui ramène au budget. Un ticket encore ouvert pour la même
   période est réutilisé au lieu d'en créer un second.

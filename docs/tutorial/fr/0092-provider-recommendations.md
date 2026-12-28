### Lire les recommandations d'économies d'Azure Advisor et d'AWS Cost Optimization Hub

1. Prérequis : un compte AWS (chapitre « Lire les coûts AWS par Cost Explorer ») ou un abonnement
   Azure (chapitre « Lire les coûts Azure par l'API Cost Management ») déjà réglé. Côté AWS,
   activer **Cost Optimization Hub** dans la console AWS Billing and Cost Management (service sans
   frais supplémentaires) et ajouter l'action `cost-optimization-hub:ListRecommendations` à la
   politique IAM de la clé. Côté Azure, le rôle **Cost Management Reader** déjà donné suffit.
2. **Configuration > Plugins > FinOps**, onglet **Sources de coûts** : modifier le compte ou
   l'abonnement et cocher **Lire aussi les recommandations d'économies**, puis **Enregistrer**.
3. **Gestion > FinOps > Optimisation**, bouton **Recommandations des fournisseurs**. Le bloc
   **D'où viennent les recommandations** liste les comptes cochés ; **Lire les recommandations**
   interroge le fournisseur, en lecture seule, et affiche le bilan (nouvelles, mises à jour, plus
   proposées). Pour une lecture chaque jour, activer la tâche `providerrecommendations` dans
   **Configuration > Actions automatiques**.
4. Les cartes donnent les **Économies mensuelles identifiées** et **réalisées**, une ligne par
   devise, et le nombre de recommandations à étudier. Chaque ligne indique la ressource (lien vers
   sa fiche FinOps et vers l'actif GLPI rattaché quand ils sont connus), la recommandation (état
   actuel, puis cible), l'économie mensuelle estimée et le statut chez le fournisseur.
5. **Changer le statut** : **Retenue** quand l'équipe fera la modification, **Écartée** avec un motif
   obligatoire (exemple fictif : « engagement d'un an refusé »). Une recommandation retenue que le
   fournisseur ne propose plus après une lecture passe en **Réalisée** et compte dans les économies
   réalisées ; une recommandation non retenue qui disparaît passe en **Plus proposée**.
6. **Créer un ticket** crée, sur ce clic seulement, un ticket prérempli (ressource, recommandation,
   économie) et l'ouvre pour le compléter ; la ligne propose ensuite **Ouvrir le ticket**.
7. Tableau de bord de GLPI : ajouter la carte **FinOps : économies identifiées et réalisées
   (recommandations des fournisseurs)**. Le plugin n'applique, ne reporte et n'écarte jamais rien
   chez le fournisseur.

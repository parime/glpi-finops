### Lire les coûts AWS par Cost Explorer

1. Dans la console AWS IAM, créer un utilisateur réservé à GLPI, lui attacher une stratégie qui
   n'autorise que l'action `ce:GetCostAndUsage` (le modèle est affiché dans la carte), puis lui créer
   une clé d'accès. Le plugin ne modifie jamais rien chez AWS. Avec le compte de gestion d'une
   organisation AWS, les coûts de tous les comptes membres sont lus.
2. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Comptes AWS (Cost
   Explorer)** : **Ajouter un compte AWS**, donner un nom, l'entité, l'identifiant de clé d'accès, la
   clé d'accès secrète, le nombre de mois lus et le nombre d'appels payants permis par lecture. Les
   clés sont chiffrées par GLPI et ne sont plus jamais affichées ; un champ vide garde la clé.
   **Tester la connexion** vérifie la clé et son droit en un seul appel.
3. **Gestion > FinOps > Import**, carte **Lire depuis AWS Cost Explorer** : cliquer sur **Lire
   maintenant**. Les coûts quotidiens non mixés par compte AWS et par service arrivent dans les
   coûts du fournisseur `aws`, comme le fichier CUR. Seuls les jours qu'AWS donne définitifs sont
   importés ; la lecture suivante ne redemande que les jours pas encore lus.
4. Chaque appel à Cost Explorer est facturé 0,01 USD par AWS, page de résultats comprise : le
   message de lecture donne le nombre d'appels faits. Un mois déjà importé d'un fichier CUR pour le
   même compte AWS est écarté, pour ne pas compter deux fois les mêmes coûts.
5. Facultatif : cocher **Lu par la tâche planifiée**, puis activer la tâche `awscostexplorer` dans
   **Configuration > Actions automatiques** (désactivée à l'installation). Elle n'appelle AWS que
   lorsqu'un nouveau mois peut être définitif.

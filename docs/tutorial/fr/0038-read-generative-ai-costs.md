### Lire les coûts d'IA générative (OpenAI, Anthropic)

1. Dans la console du fournisseur, un propriétaire de l'organisation crée une **clé
   d'administration** (Admin keys chez OpenAI, Admin API keys chez Anthropic). Une clé d'API ordinaire ne
   donne pas accès aux coûts. Le plugin n'appelle que l'API de coûts : il ne change rien et ne lit
   aucune requête ni réponse d'IA.
2. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Comptes d'IA
   générative** : ajouter un compte, avec un nom, l'entité, le fournisseur, la clé et le nombre de mois
   lus. La clé est chiffrée par GLPI et n'est plus jamais affichée ; un champ vide la garde.
3. **Gestion > FinOps > Import**, carte **Lire depuis un fournisseur d'IA générative** : cliquer sur
   **Lire maintenant**. Les jours terminés (heure UTC) arrivent avec le projet ou l'espace de travail en
   compte, le modèle en service et la clé d'API en ressource.
4. **Gestion > FinOps > Ressources** : rattacher chaque clé d'API ou projet à une application de GLPI.
   Dans **Répartition**, une règle sur le compte (projet) ou sur l'étiquette `api_key_id` donne le
   centre de coût. Budgets, anomalies et prévisions fonctionnent comme pour le cloud.
5. À savoir : les fournisseurs donnent des identifiants, pas les noms. Certains coûts n'ont pas de clé
   d'API (usage dans la console) et restent rattachés à leur projet. Un montant révisé par le
   fournisseur est corrigé à la lecture suivante, sauf dans un mois clos. Pour un autre fournisseur,
   importer ses coûts au format FOCUS ou CSV.

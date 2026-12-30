### Lire la consommation Scaleway

1. Dans la console Scaleway, créer une **application IAM** avec une politique qui ne contient que le
   droit `BillingReadOnly`, au niveau de l'organisation, puis une **clé d'API** pour cette application.
   Noter la clé secrète et l'identifiant de l'organisation.
2. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Comptes Scaleway** :
   ajouter un compte, avec un nom, l'entité, l'identifiant de l'organisation, la clé secrète et le nombre
   de mois lus. **Tester la connexion** vérifie la clé sans rien importer. La clé est chiffrée par GLPI
   et n'est plus jamais affichée ; un champ vide la garde. Changer d'organisation demande de la ressaisir.
3. **Gestion > FinOps > Import**, carte **Lire depuis Scaleway** : cliquer sur **Lire maintenant**. Le
   projet arrive en compte et en ressource, la catégorie de produit en service.
4. **Gestion > FinOps > Ressources** : rattacher chaque projet à une application de GLPI. Dans
   **Répartition**, une règle sur le compte (projet) donne le centre de coût.
5. À savoir : Scaleway donne un total par mois, sans détail par jour. Le mois en cours est corrigé à
   chaque lecture ; un mois clos ne change jamais. Les remises (données en un seul total) et les taxes ne
   sont pas importées : la facture peut différer. Ces cumuls sont écartés de la détection d'anomalies.

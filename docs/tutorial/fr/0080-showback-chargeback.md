### Répartir les coûts et préparer les relevés de refacturation

1. **Configuration > Plugins > FinOps**, onglet **Général** : la **Clé de répartition par défaut**
   (au prorata des coûts directs) est proposée à chaque nouvelle règle de refacturation ;
   l'**Étiquette du centre de coût** (`cost-center`) désigne le centre de coût d'une ligne.
2. Importer un fichier de coûts (données fictives) avec des étiquettes :

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-10-03,ovhcloud,projet-demo,Public Cloud,vm-shop-01,300,EUR,cost-center=CC-VENTES;app=boutique
   2026-10-04,ovhcloud,projet-demo,Object Storage,stock-blog,100,EUR,cost-center=CC-COM;app=blog
   2026-10-05,ovhcloud,projet-demo,Network,reseau-commun,40,EUR,
   2026-10-06,support-demo,contrat-1,Support,support,60,EUR,cost-center=CC-COMMUN
   ```

3. **Gestion > FinOps > Répartition** : choisir les mois (**Du**, **Au**) et **Réparti par** (entité
   GLPI, centre de coût, étiquette avec sa **Clé d'étiquette** comme `app`, service, fournisseur ou
   compte), puis **Afficher**. Le relevé de **showback** donne le coût et la part de chaque
   destinataire ; la ligne **Non affecté** montre les coûts qui ne portent pas la valeur (ici les
   40 EUR de réseau sans étiquette). **Exporter en CSV** télécharge le relevé.
4. **Nouvelle règle de refacturation** : nom, entité (et entités filles), **Destinataires** (par
   exemple Centre de coût), **Coûts partagés** (les coûts non affectés sont toujours partagés ; on
   peut y ajouter un centre de coût comme `CC-COMMUN` ou une étiquette `shared=yes`) et **Clé de
   répartition** : directe, au prorata des coûts directs, à parts égales ou clé manuelle (une ligne
   `CC-VENTES=60` par destinataire, 100 % au plus).
5. Ouvrir la règle dans la liste : le **Relevé de refacturation** de la période donne, par
   destinataire, les coûts directs, la part des coûts partagés et le total. Avec l'exemple et le
   prorata, les 100 EUR partagés (40 de réseau et 60 de support) vont pour 75 EUR à CC-VENTES et
   25 EUR à CC-COM. Ce qui n'est pas réparti reste affiché en **Non affecté**. Le relevé s'exporte
   en CSV pour être transmis : rien n'est comptabilisé dans GLPI.

### Repérer les hausses brutales de coût (anomalies)

1. **Configuration > Plugins > FinOps**, onglet **Général** : **Seuil d'anomalie** (3 écarts
   habituels), **Fenêtre de référence des anomalies** (28 jours), **Hausse minimale d'une anomalie**
   (10, dans la devise des coûts) et la case **Envoyer une notification GLPI pour chaque nouvelle
   anomalie** (désactivée par défaut ; destinataires dans Configuration > Notifications, notification
   « FinOps - Cost anomaly »).
2. Importez des coûts quotidiens sur au moins une semaine. Exemple (données fictives) : un service à
   20 EUR par jour qui passe à 200 EUR le dernier jour.

   ```csv
   date,provider,account,service,resource,cost,currency
   2026-11-01,demo-cloud,compte-demo,Compute,vm-demo,20,EUR
   2026-11-02,demo-cloud,compte-demo,Compute,vm-demo,20,EUR
   ...
   2026-11-15,demo-cloud,compte-demo,Compute,vm-demo,200,EUR
   ```

3. **Gestion > FinOps > Anomalies** : le bloc **Comment les anomalies sont détectées**, à ouvrir sous la
   liste, rappelle la méthode avec les seuils en vigueur. **Détecter maintenant** recalcule les 31 derniers jours des
   entités de la session ; l'action automatique `costanomalies` le fait chaque jour pour toutes les
   entités.
4. Chaque ligne donne le jour, le fournisseur et le service, le **coût du jour**, le **coût
   quotidien habituel** (médiane des jours précédents), la hausse et sa gravité (**Modérée** ou
   **Forte**, avec le score). Chaque devise forme sa propre série : les montants ne sont jamais
   additionnés entre devises.
5. Sur le tableau de bord de GLPI, la carte **FinOps : anomalies de coût des 30 derniers jours**
   donne leur nombre et ouvre cette page.

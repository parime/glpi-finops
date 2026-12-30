### Lire les coûts Google Cloud dans BigQuery

1. Dans la console Google Cloud, **Facturation > Exportation Billing** : activer l'export **standard**
   (coûts par projet et par service) ou **détaillé** (coût de chaque ressource) vers un jeu de données
   BigQuery (https://docs.cloud.google.com/billing/docs/how-to/export-data-bigquery-setup). Les premières
   données peuvent mettre plusieurs heures à arriver ; les mois antérieurs ne sont pas tous repris.
2. Créer un **compte de service** réservé à GLPI, avec deux rôles seulement : **Lecteur de données
   BigQuery** (BigQuery Data Viewer) sur ce jeu de données, et **Utilisateur de tâche BigQuery** (BigQuery
   Job User) sur le projet qui lance les requêtes. Lui créer une clé au format **JSON**.
3. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Connexions Google Cloud
   (BigQuery)** : **Ajouter une connexion Google Cloud**, donner un nom, l'entité, le nom complet de la
   table (`projet.jeu.gcp_billing_export_v1_...`), le nombre de mois et le plafond de volume, puis coller
   tout le contenu du fichier JSON. La clé est chiffrée par GLPI et n'est plus jamais affichée ; un champ
   vide la garde. **Tester la connexion** vérifie la clé et les droits, sans rien importer. Supprimer
   ensuite le fichier JSON de votre poste.
4. **Gestion > FinOps > Import**, carte **Lire depuis Google Cloud** : cliquer sur **Estimer**. Google
   facture une requête au volume lu (https://cloud.google.com/bigquery/pricing) ; l'estimation est
   gratuite et affiche ce volume. Cliquer ensuite sur **Lire maintenant**. Une lecture qui dépasserait le
   plafond (10 Gio au départ) est refusée avant d'être lancée, et n'est pas facturée.
5. Les coûts arrivent par jour, projet et service. Les crédits et remises sont des lignes négatives à
   part ; les taxes, ajustements et arrondis sont importés aussi, pour retrouver le total de la facture.
   Les étiquettes Google sont reprises, avec `gcp:credit_type`, `gcp:cost_type` ou
   `gcp:adjustment_type` pour ces lignes particulières.
6. À savoir : le mois d'une ligne est celui de sa **facture**, qui peut différer du jour d'usage (un usage
   de la fin août peut être facturé en septembre). Les tableaux par mois et l'export comptable suivent la
   facture ; les budgets, les anomalies et les prévisions suivent le jour d'usage, à l'heure du Pacifique
   comme chez Google.
7. Google peut ajouter des lignes tardives après coup : relancer la lecture corrige les montants
   déjà importés, sans doublon. Un mois clos ne change jamais. Un mois déjà importé d'une autre source
   pour le même projet (fichier FOCUS, autre type d'export) est écarté, pour ne pas compter deux fois les
   mêmes coûts.

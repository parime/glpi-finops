### Compter les contrats et les licences à côté du cloud

1. **Configuration > Plugins > FinOps**, onglet **Contrats et licences** : activez les contrats, les
   licences ou les deux, et indiquez la monnaie de ces montants (GLPI n'en enregistre pas).
2. **Gestion > FinOps > Coûts**, bouton **Contrats et licences** : chaque contrat (onglet **Coûts** de
   sa fiche) et chaque licence (valeur de l'onglet **Gestion**) apparaît avec son échéance, ses montants
   et la période sur laquelle ils sont répartis. Rien n'est encore compté.
3. Cochez les lignes à ajouter aux totaux, choisissez **Compter**, puis **Appliquer**. Si la facture
   arrive déjà par une source importée, ou si la licence est suivie dans la page Microsoft 365,
   choisissez plutôt cette réponse : elle reste hors du total. Une licence liée à un contrat qui porte
   un coût est couverte par ce contrat et n'est jamais comptée en plus.
4. Le tableau du haut montre, pour chacun des 12 derniers mois, les coûts importés, les contrats, les
   licences et le total, avec une table par monnaie.
5. Filtrez sur **À échéance**, **Expirés** ou **À vérifier** (abonnement sans contrat actif, contrat actif
   sans licence liée ou sans ligne de coût en cours), puis **Exporter (CSV)** si besoin.

À savoir : un contrat reconduit n'ajoute rien tant qu'une nouvelle ligne de coût n'est pas saisie. Un
mois clos garde les montants de sa clôture. Vous ne voyez que ce que vos droits GLPI laissent lire. Pour
être prévenu par courriel avant une échéance, activez les alarmes de GLPI sur les contrats et les
licences (**Administration > Entités**, onglet **Notifications**).

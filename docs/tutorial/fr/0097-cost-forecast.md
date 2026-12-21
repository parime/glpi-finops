### Prévoir les coûts et suivre leurs tendances

1. **Gestion > FinOps > Coûts**, bouton **Prévisions et tendances** : une section par devise. La carte de gauche projette la fin du
   mois en cours (coût consommé, nombre de jours connus et fourchette probable) ; les suivantes
   prévoient les trois prochains mois, chacun avec sa fourchette.
2. Il faut au moins 3 mois complets de coûts pour prévoir les mois suivants. Exemple (données
   fictives) : 100, 110 et 120 EUR en janvier, février et mars donnent une prévision qui continue la
   hausse de 10 EUR par mois.

   ```csv
   date,provider,account,service,resource,cost,currency
   2026-01-01,demo-cloud,compte-demo,Compute,vm-demo,100,EUR
   2026-02-01,demo-cloud,compte-demo,Compute,vm-demo,110,EUR
   2026-03-01,demo-cloud,compte-demo,Compute,vm-demo,120,EUR
   ```

3. Le tableau des mois montre les coûts connus, le mois en cours puis les mois prévus. Les tableaux
   **Tendance par fournisseur** et **Tendance par service** indiquent, pour chacun, le coût du
   dernier mois, la moyenne mensuelle et un badge **En hausse**, **En baisse** ou **Stable**.
4. Comparez avec **Gestion > FinOps > Budgets** pour agir avant un dépassement.
5. Sur le tableau de bord de GLPI, les cartes **FinOps : coût projeté en fin de mois** et **FinOps :
   coûts des derniers mois et prévision** reprennent ces chiffres dans la devise principale.

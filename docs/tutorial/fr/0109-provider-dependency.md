### Mesurer la dépendance à un fournisseur

1. **Gestion > FinOps > Coûts**, bouton **Dépendance aux fournisseurs** : chaque fournisseur apparaît avec
   sa part de la dépense, son coût sur la période et celui du dernier mois terminé. Choisissez 1, 3, 6 ou
   12 mois ; le mois en cours, incomplet, n'est jamais compté.
2. En bas des tableaux, **Relier un fournisseur à un fournisseur GLPI** : choisissez par exemple `aws`,
   puis la fiche du fournisseur dans GLPI, et cliquez sur **Rattacher**. Un fournisseur de coûts peut avoir
   plusieurs fiches.
3. Si le plugin GRC Manager est actif, la criticité et les risques ouverts du fournisseur s'affichent à
   côté de son nom, ainsi que les processus métier qui en dépendent.
4. Le tableau **Coût des processus métier** additionne les coûts des éléments liés à chaque processus dans
   GRC Manager (onglet **Dépendances**) et rattachés à une ressource dans FinOps.

À savoir : un élément partagé par plusieurs processus compte dans chacun d'eux, leurs coûts ne
s'additionnent donc pas. Relier un fournisseur demande le droit de modifier de FinOps et l'accès à
l'entité de la fiche. Vous ne voyez que les fournisseurs et les processus que GLPI et GRC Manager vous
laissent lire ; rien n'est modifié dans GRC Manager.

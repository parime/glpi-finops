### Connaître le coût complet d'une application

1. Dans GLPI, **Gestion > Applicatifs**, ouvrez une application et ajoutez ses serveurs et ses logiciels dans
   l'onglet **Éléments**, ses contrats dans l'onglet **Contrats**.
2. Dans FinOps, rattachez les ressources facturées à ces serveurs ou à l'application (onglet **Ressources**),
   puis choisissez les contrats et les licences à compter (**Coûts > Contrats et licences**).
3. L'onglet **Coût** de l'application donne le total des 12 derniers mois terminés, le détail par nature et
   par mois, puis chaque élément avec la part comptée. **Aucun coût connu** signale ce qui manque au total.
4. **Gestion > FinOps > Coûts**, bouton **Coût des applications** : le total de chaque application sur 1, 3, 6
   ou 12 mois, une table par monnaie.

La règle : chaque coût n'est compté qu'une fois, et ce que partagent plusieurs éléments ou applications est
divisé en parts égales entre eux. Exemple : un serveur à 100 € par mois utilisé par deux applications compte
pour 50 € dans chacune ; un contrat qui couvre quatre serveurs, dont un seul dans l'application, y compte pour
un quart.

À savoir : le total est marqué **partiel** si vos droits ou vos entités vous cachent un élément. Les liens
d'aujourd'hui s'appliquent à tous les mois affichés, même clos. Le prix d'achat du matériel n'est pas compté.
Si le plugin GRC Manager est actif, les processus métier qui dépendent de l'application s'affichent aussi.

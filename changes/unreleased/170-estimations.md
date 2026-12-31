### Added

- **Estimation du coût avant déploiement** (issue #170), désactivée par défaut : **Configuration > Plugins > FinOps >
  Achats**, puis onglet **Estimation FinOps** d'un ticket, d'un changement ou d'un projet.
  - **Lignes** : ressource, quantité, prix mensuel ou horaire, durée ; total par mois et sur 12 mois, dans la devise de
    référence avec les taux de change saisis.
  - **Budget visé** : ce qui resterait après l'estimation. Une estimation n'est jamais ajoutée au réalisé, à l'engagé ni
    au budget.
  - **Import d'un fichier JSON d'Infracost** (toute l'infrastructure ou seulement ce que le changement ajoute). GLPI
    n'exécute pas Infracost et n'appelle pas son service.
  - **Prix publics d'Azure** sur clic, après une autorisation séparée : seuls la région, la taille et la devise sont
    envoyés à Microsoft. Le prix est daté ; un prix introuvable est dit, jamais deviné.
  - **Machine virtuelle sur site** : prix repris de la grille de la plateforme de virtualisation.
  - **Estimation et coût réel** côte à côte quand des éléments liés au ticket, au changement ou au projet ont des
    coûts importés.
  - **Export CSV**, au format de l'export comptable.

### Added

- **Réservations et plans d'économies** (issue #20) : **Gestion > FinOps > Optimisation > Engagements** montre,
  mois par mois, l'utilisation de chaque engagement, la couverture de l'usage par service et les échéances, à
  partir des exports AWS (Cost and Usage Report), Azure et FOCUS importés.
  - Une donnée absente de l'export est annoncée comme telle, jamais affichée à 0 %. Seul l'export AWS donne
    la date de fin.
  - Un bouton crée le contrat GLPI qui porte l'échéance ; rien n'est créé sans ce clic.
  - Les fichiers importés avant cette version sont à supprimer du journal des imports, puis à réimporter.

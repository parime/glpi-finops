### Exporter les coûts d'un mois pour la comptabilité

1. **Configuration > Plugins > FinOps**, onglet **Général** : choisir le format que votre logiciel
   de comptabilité importe. **Export comptable : séparateur de colonnes** (point-virgule par
   défaut), **séparateur décimal** (virgule par défaut) et **encodage** (UTF-8 avec marque d'ordre
   des octets, qui s'ouvre avec ses accents dans Excel ; Windows-1252 ou ISO-8859-15 pour un
   logiciel plus ancien).
2. **Gestion > FinOps > Répartition**, encadré **Export comptable** : choisir le **Mois** (par
   exemple `2026-10` avec les coûts fictifs de l'étape sur la répartition) puis **Exporter pour la
   comptabilité**. Le fichier donne une ligne par entité, centre de coût et devise : mois, entité,
   identifiant de l'entité, centre de coût (vide pour les coûts sans étiquette `cost-center`),
   montant, devise et nombre de lignes de coût. Seules les entités dans lesquelles vous travaillez
   sont exportées ; une valeur qui commence par `=`, `+`, `-` ou `@` est précédée d'une apostrophe
   pour qu'aucun tableur ne l'exécute comme une formule.
3. Pour figer le mois une fois transmis, cocher **Clore le mois** avant d'exporter. Les coûts de ce
   mois ne peuvent plus être importés ni supprimés dans ces entités : un nouvel import les compte à
   part (« dans un mois clos ») et un import qui contient des coûts du mois ne se supprime plus.
4. Le **Journal des exports** garde chaque export (date, auteur, mois, entité, nombre de lignes,
   totaux, format) et chaque réouverture. Les **Mois clos** sont listés au-dessus ; **Rouvrir**
   (droit de purge) rend le mois de nouveau modifiable dans vos entités, par exemple pour importer
   une facture rectificative, puis on exporte et on clôt de nouveau.

L'export comptable demande le droit de modification sur FinOps : il est journalisé et peut clore
le mois. Avec le seul droit de lecture, le tableau de consommation reste exportable en CSV.

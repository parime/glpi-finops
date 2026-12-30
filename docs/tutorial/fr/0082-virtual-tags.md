### Compléter ou regrouper les étiquettes avec vos propres règles

Quand les étiquettes du fournisseur manquent ou s'écrivent de plusieurs façons (`prod`, `PRD`,
`Production`), une **étiquette virtuelle** donne la bonne valeur dans le plugin. Rien ne change chez le
fournisseur, ni dans les coûts importés.

1. **Gestion > FinOps > Répartition**, bouton **Étiquettes virtuelles**, puis **Nouvelle étiquette
   virtuelle**. Il faut le droit **Rattacher des ressources aux actifs, gérer les budgets**.
2. **Nom de l'étiquette** : par exemple `environnement`. Avec le nom d'une étiquette du fournisseur, elle
   la remplace dans le plugin. Avec le nom de l'étiquette du centre de coût (`cost-center`), elle fixe le
   centre de coût.
3. **Règles, dans l'ordre** : choisissez un champ (fournisseur, compte, service, région, ressource,
   étiquette du fournisseur, ou nom, groupe et lieu de l'actif rattaché), une comparaison, puis la valeur.
   Exemple : **Étiquette du fournisseur** `env` **est l'une de** `prod; PRD; production`, alors attribuer
   `Production`. La première règle qui convient l'emporte ; changez le numéro d'**Ordre** pour la déplacer.
4. **Quand aucune règle ne convient** : laisser le coût **non affecté** (choix proposé), garder
   l'étiquette du fournisseur de même nom, ou utiliser une valeur par défaut.
5. **Aperçu, sans enregistrer** : pour les mois choisis, le tableau donne les lignes et le montant pris
   par chaque règle, puis ce qui reste non affecté. Le total est toujours celui des coûts importés.
6. **Enregistrer**. Le lien **Voir les coûts répartis par cette étiquette** ouvre la répartition.

L'étiquette virtuelle sert ensuite comme une étiquette ordinaire : répartition et relevés de refacturation,
budgets, export comptable, centre de coût des coûts du support. La page **Ressources** indique combien de
ressources elle complète pour les étiquettes obligatoires.

À savoir :

- L'étiquette agit dans son entité et, si vous le demandez, dans les entités filles. Une entité fille peut
  avoir la sienne, de même nom : elle l'emporte chez elle.
- **Un mois clos garde ses chiffres** : ses règles sont conservées à la clôture. Un mois clos avant la
  création de l'étiquette garde les étiquettes du fournisseur. Rouvrir le mois applique les règles actuelles.
- La région est lue dans les fichiers importés à partir de cette version (CSV avec une colonne `region`,
  FOCUS, AWS, Azure). Les coûts déjà importés n'ont pas de région et ne sont pas modifiés.

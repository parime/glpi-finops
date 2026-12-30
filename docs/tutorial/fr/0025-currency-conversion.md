### Voir un total quand les coûts sont en plusieurs devises

1. **Configuration > Plugins > FinOps**, champ **Devise de référence** : indiquez un code, par exemple `EUR`. Vide,
   rien n'est converti.
2. **Gestion > FinOps > Import**, bloc **Taux de change mensuels** : saisissez le taux de chaque mois, ou importez un
   fichier CSV. Il faut pouvoir importer des coûts dans l'entité racine, car les taux servent à toutes les entités.
3. **Gestion > FinOps > Coûts** affiche alors le **Total converti** à côté des montants d'origine, avec les taux
   utilisés. **Contrats et licences**, **Coût des applications** et l'onglet **Coût** d'une application aussi.

**Le sens du taux** : c'est la valeur de 1 unité de l'autre devise, dans votre devise de référence. Si 1 USD vaut
0,92 EUR et que votre référence est l'euro, saisissez `0.92`.

Exemple de fichier CSV :

```csv
month,currency,rate,reference_currency
2026-01,USD,0.92,EUR
2026-01,GBP,1.15,EUR
```

La colonne `reference_currency` est facultative : elle évite d'importer un fichier fait dans l'autre sens. Si une
ligne est fausse, rien n'est importé.

À savoir :

- Il manque un taux ? Le montant de ce mois n'est pas converti, il est signalé et le total est marqué **partiel**.
- Une fois un mois clos, ses taux ne changent plus. Rouvrez le mois pour les corriger ; un taux manquant peut
  être ajouté.
- L'export comptable, les tableaux de bord, les budgets et les vues enregistrées restent dans la devise d'origine.

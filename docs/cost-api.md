# API de lecture des coûts / Cost reading API

[Français](#français) | [English](#english)

## Français

`GlpiPlugin\Finops\CostApi` donne les coûts importés aux autres plugins de GLPI. C'est la seule classe de
FinOps dont le contrat est stable : ne lisez ni les tables ni les autres classes.

```php
$api = 'GlpiPlugin\Finops\CostApi';
if (Plugin::isPluginActive('finops') && class_exists($api) && $api::VERSION >= 1 && $api::isAvailable()) {
    $rows = $api::forItems('Computer', [12, 15], '2026-01', '2026-03');
}
```

| Méthode | Depuis | Lignes rendues |
|---|---|---|
| `isAvailable(): bool` | 1 | la session a-t-elle le droit de lecture de FinOps ? |
| `itemtypes(): array` | 1 | types d'éléments qui peuvent porter un coût |
| `byProvider($from, $to)` | 1 | `provider, month, currency, cost` |
| `byAccount($from, $to, $provider = null)` | 1 | `provider, account, month, currency, cost` |
| `forItems($itemtype, $ids, $from, $to)` | 1 | `itemtype, items_id, provider, month, currency, cost` |
| `forSupplier($suppliersId, $from, $to)` | 1 | `provider, month, currency, cost` |

- **Période** : deux mois `AAAA-MM`, bornes comprises ; sinon `InvalidArgumentException`. Un mois sans coût
  n'a pas de ligne.
- **Monnaies** : une ligne par monnaie, sans conversion ni arrondi. N'additionnez pas deux monnaies.
- **Droits** : ceux de la session. Sans droit FinOps, la liste est vide ; `isAvailable()` distingue ce cas
  d'une absence de coût. Seules les entités de la session comptent, et l'élément ou le fournisseur de GLPI
  doit être lisible. Une tâche automatique, sans session, ne lit donc rien.
- **Contenu** : coûts importés seulement, sans les contrats et licences de GLPI, la répartition d'un
  cluster Kubernetes ni les règles de refacturation. `forSupplier()` suit les liens choisis dans la page
  **Dépendance aux fournisseurs**.
- **Version** : `CostApi::VERSION` augmente à chaque ajout de méthode ou de clé. Ce qui est publié n'est ni
  retiré ni modifié.

## English

`GlpiPlugin\Finops\CostApi` gives the imported costs to the other GLPI plugins. It is the only FinOps class
with a stable contract: do not read the tables or the other classes. See the example and the table above
(columns: method, first version, returned rows).

- **Period**: two months as `YYYY-MM`, both included; otherwise `InvalidArgumentException`. A month without
  cost has no row.
- **Currencies**: one row per currency, neither converted nor rounded. Do not add two currencies up.
- **Rights**: those of the session. Without the FinOps right the list is empty; `isAvailable()` tells this
  apart from an absence of cost. Only the entities of the session count, and the GLPI item or supplier must
  be readable. An automatic action, without a session, therefore reads nothing.
- **Content**: imported costs only, without the GLPI contracts and licenses, the split of a Kubernetes
  cluster or the chargeback rules. `forSupplier()` follows the links chosen on the **Provider dependency**
  page.
- **Version**: `CostApi::VERSION` increases with each new method or key. What is published is neither
  removed nor changed.

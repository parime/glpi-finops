### Lire l'empreinte carbone à côté des coûts

Désactivée par défaut. FinOps affiche les émissions en kg CO2e : les **chiffres des fournisseurs**, importés d'un
fichier, et, si vous le voulez, une **estimation** pour le reste. Les deux ne sont jamais additionnés.

1. **Configuration > Plugins > FinOps**, onglet **Général**, carte **Empreinte carbone** : cocher **Afficher l'empreinte
   carbone**. Pour estimer les coûts sans chiffre du fournisseur, choisir un **jeu de facteurs**. Enregistrer.
2. Produire le fichier du fournisseur :
   - **AWS** : console Billing and Cost Management > **Data Exports**, export standard de la table **Carbon emissions**,
     toutes les colonnes, format CSV
     ([documentation](https://docs.aws.amazon.com/cur/latest/userguide/carbon-emissions-columns.html)).
   - **Azure** : rapport **ItemDetailsReport**, catégorie **Resource**, scopes 1, 2 et 3, d'un seul mois, avec l'API ou
     le script de Microsoft
     ([documentation](https://learn.microsoft.com/en-us/azure/carbon-optimization/tutorial-export-python)). Le CSV du
     portail n'est pas lu.
   - **Google Cloud** : export de **Carbon Footprint** vers BigQuery, puis la table en JSON (une ligne par objet) ou le
     résultat de la requête publiée par Google
     ([documentation](https://docs.cloud.google.com/carbon-footprint/docs/export)).
3. **Gestion > FinOps > Import**, bouton **Importer un fichier d'émissions** : choisir l'entité qui porte les coûts,
   déposer le fichier, vérifier l'aperçu, confirmer. Pour Azure, donner aussi le mois et confirmer les scopes : le
   rapport ne les dit pas.
4. **Gestion > FinOps > Coûts**, bouton **Carbone** : choisir le détail (mois, fournisseur, service, région,
   application) et la période. Lire d'abord la part des **coûts sans donnée carbone**.

**Comment lire les chiffres**

| Colonne | D'où elle vient |
|---|---|
| Chiffre du fournisseur | calculé par AWS, Azure ou Google Cloud, scopes 1, 2 et 3 du fournisseur (votre scope 3) |
| Estimation | montant dépensé x facteur : un ordre de grandeur, pas une mesure |
| Coût sans donnée carbone | ni l'un ni l'autre ; la raison est donnée sous le tableau |

- **Fondée sur le marché** tient compte des contrats d'électricité du fournisseur, **fondée sur le lieu** utilise
  l'électricité moyenne de l'endroit. Ce sont deux vues des mêmes émissions : ne pas les additionner.
- Un compte présent dans le fichier du fournisseur n'est jamais estimé.
- Par application, le chiffre propre à la ressource est utilisé (Azure). AWS et Google Cloud n'en donnent pas : le total
  du compte est réparti selon le coût et devient une estimation.
- Les machines sur site ne sont pas estimées avec le jeu fourni. Pour les ordinateurs, les moniteurs et le réseau, voir
  le plugin Carbon de GLPI.

**Jeux de facteurs.** Le jeu fourni est une moyenne des États-Unis pour l'hébergement (EPA, version 1.3.0, domaine
public) : 0,093 kg CO2e par dollar de 2022. Il ne connaît ni la région ni le service. Un coût en euros demande le taux du
dollar pour ce mois (étape {{step:0025-currency-conversion}}). Exemple : 300 € à 1 USD = 0,90 € font 333,33 USD, soit
31 kg CO2e. Pour un facteur plus proche de votre cas, ajoutez votre jeu dans la même carte, avec sa source et sa licence.

**À savoir** : les fournisseurs publient leurs chiffres avec plusieurs semaines de retard et les corrigent. Importer de
nouveau le fichier corrige les mois ouverts ; un mois clos doit être rouvert.

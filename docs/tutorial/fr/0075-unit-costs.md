### Suivre le coût d'un utilisateur, d'un poste ou d'un ticket

1. Ouvrez **Gestion > FinOps > Coûts**, puis **Coûts unitaires**, et cliquez sur **Nouvelle métrique**.
2. Donnez un nom (« Cloud par utilisateur »), l'unité et les coûts à diviser (toute l'entité,
   un fournisseur, un compte, un centre de coût ou une étiquette) ; les valeurs connues sont proposées.
   La devise, l'entité et les alertes sont dans **Autres réglages**.
3. Choisissez d'où viennent les valeurs mensuelles :
   - **saisie ou fichier CSV** (`mois;valeur`, par exemple `2026-01;250`) pour vos clients ou transactions ;
   - **GLPI** : utilisateurs actifs, ordinateurs, tickets résolus dans le mois ou résultats d'une
     recherche enregistrée. Utilisateurs, ordinateurs et recherches se comptent tels qu'ils sont
     aujourd'hui : l'historique se construit mois après mois. Les tickets se recomptent sur les
     12 derniers mois.
4. Lisez le tableau : coût, valeur, coût unitaire et évolution. Un mois sans valeur, à zéro ou sans
   coût importé affiche **Non calculable** et la raison.
5. Facultatif : dans **Autres réglages**, indiquez un coût unitaire maximal ou une hausse en % pour recevoir une alerte
   (tâche automatique `unitcostalerts`, modèle dans Configuration > Notifications).

Les chiffres ne sont montrés qu'aux personnes qui voient toutes les entités de la métrique.

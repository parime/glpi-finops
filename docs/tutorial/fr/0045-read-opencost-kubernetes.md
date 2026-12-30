### Répartir le coût d'un cluster Kubernetes (OpenCost)

[OpenCost](https://opencost.io) est un outil gratuit installé dans le cluster. Il calcule ce que
coûtent chaque namespace et chaque charge de travail. Le plugin lit seulement son
[API `/allocation`](https://opencost.io/docs/integrations/api) ; il n'écrit jamais dans le cluster.

1. Publier l'API d'OpenCost (port 9003) en **https**, derrière un ingress ou un proxy inverse, car
   OpenCost n'a ni HTTPS ni mot de passe. Limiter l'accès au serveur GLPI ou demander un jeton
   « Bearer » dans le proxy.
2. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Clusters Kubernetes
   (OpenCost)** : **Ajouter un cluster Kubernetes**. Donner un nom, l'entité qui reçoit déjà le coût
   des nœuds, l'adresse, le jeton si besoin, et la **devise d'OpenCost** (celle de ses réglages de
   prix : OpenCost ne l'envoie pas).
3. Répondre à **Comment ce cluster est-il facturé ?** pour ne jamais compter deux fois le même coût :
   - **Ses nœuds sont déjà dans les coûts importés** (choix par défaut) : le coût des nœuds, venu
     d'AWS, d'Azure, d'OVHcloud, de Sangfor ou d'un fichier, est réparti entre les namespaces. Aucun
     total ne change. Choisir dans **Coûts qui paient les nœuds** le fournisseur, le compte, le service
     ou l'étiquette (`clé=valeur`) à répartir. Sans ce choix, seule l'estimation est affichée.
   - **Il n'est facturé nulle part ailleurs** (serveurs à vous, par exemple) : ses coûts sont ajoutés
     aux totaux, une fois chaque mois terminé.
4. **Gestion > FinOps > Import**, carte **Lire depuis OpenCost (Kubernetes)** : **Lire maintenant**.
   Seuls les jours terminés (heure UTC) sont lus, une seule fois chacun : relire ne crée aucun doublon.
5. La page du cluster montre, par namespace et par charge de travail, le coût selon OpenCost et la part
   du coût facturé. La **capacité inutilisée** (payée, mais utilisée par aucune charge de travail) est
   une ligne à part ; un réglage permet de la partager entre les namespaces.
6. Colonne **Application dans GLPI** : une application du même nom que le namespace est proposée (le
   plugin Inventaire Docker en crée une par namespace). Cliquer sur **Rattacher**. L'onglet FinOps de
   l'application montre alors sa part du cluster.
7. **Gestion > FinOps > Répartition** : l'axe **Étiquette** avec la clé `namespace` montre le coût des
   nœuds réparti entre les namespaces.

Prometheus ne garde que 15 jours par défaut. Pour ne perdre aucun jour, cocher **Lecture planifiée**
et activer l'action automatique **opencostallocation** (Configuration > Actions automatiques).

Bon à savoir :

- Une lecture en échec garde les jours déjà lus ; la suivante reprend à cet endroit.
- Changer de réponse à l'étape 3 recalcule les mois non clos. Un mois clos ne change plus.
- Supprimer un cluster garde les lignes de coût déjà ajoutées aux totaux. Avant de l'ajouter de
  nouveau, supprimer ses imports dans **Gestion > FinOps > Import**, sinon ses coûts compteraient deux
  fois.

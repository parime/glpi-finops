### Repérer les machines inactives ou trop grandes de Google Cloud

Google signale gratuitement les machines virtuelles qui ne servent plus et celles qui sont trop grandes. Le
plugin peut lire ces recommandations. Il ne fait que lire : il n'arrête et ne modifie jamais une machine.
La lecture est décochée par défaut.

1. Prérequis : une connexion Google Cloud déjà réglée (chapitre « Lire les coûts Google Cloud dans
   BigQuery »).
2. Dans Google Cloud, choisir le **projet où le compte de service a été créé** et activer l'**API
   Recommender** (https://docs.cloud.google.com/recommender/docs/enabling).
3. Sur **chaque projet à contrôler**, menu **IAM**, donner au compte de service un rôle de plus :
   **Lecteur de recommandations Compute** (Compute Recommender Viewer, `roles/recommender.computeViewer`,
   https://docs.cloud.google.com/iam/docs/roles-permissions/recommender). C'est un rôle en lecture seule.
   Ne donner ni Éditeur ni Administrateur.
4. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Connexions Google Cloud
   (BigQuery)** : ouvrir **Modifier**, cocher **Lire aussi les recommandations d'économies**, puis remplir si
   besoin :
   - **Zones à contrôler** : par exemple `europe-west1-b, europe-west9-a`. Vide : les zones des machines
     trouvées dans les coûts des 45 derniers jours. Cela demande un export de facturation **détaillé** ; avec
     un export standard, écrire les zones ;
   - **Projets à contrôler** : vide, ce sont les projets de ces machines ou, si des zones sont écrites, le
     projet du compte de service. Changer cette liste demande de coller la clé de nouveau.
5. **Gestion > FinOps > Optimisation**, bouton **Recommandations des fournisseurs**, puis **Lire les
   recommandations** sur la ligne de la connexion. Le suivi est le même que pour AWS et Azure (chapitre
   précédent) : retenue, écartée avec un motif, ticket proposé. L'alerte sur les ressources sous-utilisées
   en tient compte.
6. Si la lecture échoue, le message dit quoi corriger, avec le projet et la zone en cause :
   - le compte de service n'a pas le droit de lire : refaire l'étape 3 sur ce projet ;
   - l'API Recommender n'est pas activée : refaire l'étape 2, puis attendre quelques minutes ;
   - projet ou zone inconnus : corriger leur écriture dans les réglages ;
   - nombre de lectures atteint : sans contrat de support, Google en accorde 100 par jour et par organisation
     (https://docs.cloud.google.com/recommender/quotas). Le plugin en fait au moins deux par zone, et 45 au
     plus par lecture, pour 20 zones au plus. Attendre le lendemain ou réduire la liste.
7. À savoir :
   - Google calcule ces recommandations une fois par jour, sur 14 jours pour une machine inactive
     (https://docs.cloud.google.com/compute/docs/instances/idle-vm-recommendations-overview) et sur 8 jours
     pour une machine trop grande
     (https://docs.cloud.google.com/compute/docs/instances/apply-machine-type-recommendations-for-instances).
     Certaines machines n'en reçoivent pas (avec GPU, avec disque SSD local, gérées par GKE) ;
   - l'économie est celle que Google estime, dans la devise qu'il indique, ramenée à 30 jours. Une machine
     arrêtée paie encore ses disques ;
   - une même machine peut être proposée à l'arrêt et à la réduction : le total ne compte que la plus grande
     des deux économies ;
   - les conseils d'agrandir une machine ne sont pas repris : ce ne sont pas des économies.

### Repérer les ressources sous-utilisées (VM zombies)

1. **Configuration > Plugins > FinOps**, onglet **Général** : **Seuil de CPU faible** (5 %),
   **Fenêtre d'observation** (14 jours) et **Économie estimée d'une taille plus petite** (50 % du
   coût mensuel) règlent les constats.
2. Le plugin ne lit que des coûts : il ne repère que ce que les données importées montrent. La
   lecture Sangfor SCP donne seule l'état des VM (`power`). Un fichier CSV peut ajouter, dans sa
   colonne `tags`, l'état (`power=off`), l'attachement d'un disque ou d'une adresse IP
   (`attached=no`), la quantité consommée (`usage=0`) ou l'utilisation CPU moyenne du jour en %
   (`cpu_avg=1.5`). Exemple (données fictives), daté des derniers jours :

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-11-01,demo-cloud,compte-demo,Compute,vm-oubliee,3,EUR,power=off;owner=jdupont
   2026-11-01,demo-cloud,compte-demo,Block storage,disque-libre,1,EUR,attached=no
   2026-11-01,demo-cloud,compte-demo,Compute,vm-calme,4,EUR,cpu_avg=1.5
   ```

3. **Gestion > FinOps > Optimisation** : les cartes donnent les **Constats à traiter**, l'**Économie
   mensuelle estimée** et les **Constats justifiés**. Le bloc **Ce que vos données permettent de
   mesurer**, à ouvrir sous la liste, indique pour chaque constat (VM arrêtée mais facturée, disque non attaché, adresse IP
   réservée non utilisée, facturée sans usage, CPU faible) combien de ressources portent la donnée,
   ou **Non mesurable : aucune donnée** ; il liste aussi ce que les sources actuelles ne mesurent
   jamais (mémoire, réseau, CPU des VM Sangfor, état des ressources OVHcloud).
4. Chaque ligne donne la ressource (lien vers sa fiche), la preuve du constat, le **coût mensuel**
   (dernier mois connu), l'**économie estimée** et l'action proposée. Rien n'est arrêté ni
   supprimé par le plugin.
5. **Créer un ticket** crée, sur ce clic seulement, un ticket prérempli dans l'entité de la
   ressource, avec le propriétaire (étiquette `owner`) en observateur, et l'ouvre pour le compléter.
   Le ticket reçoit un onglet **Optimisation FinOps** qui ramène à la ressource ; tant qu'il est
   ouvert, la ligne propose **Ouvrir le ticket** au lieu d'en créer un second.
6. Une ressource gardée volontairement (machine de secours, archive) : **Marquer comme justifiée**,
   avec la raison et une **Date de revue**. Le constat passe dans **Constats justifiés** jusqu'à
   cette date, puis revient dans la liste avec le badge **À revoir**. **Retirer la justification**
   le remet aussitôt à traiter.
7. **Être prévenu** : **Configuration > Plugins > FinOps**, onglet **Général**, case **Alerter sur les
   nouvelles ressources sous-utilisées** (décochée par défaut). Une notification par entité et par jour au
   plus, avec les nouveaux constats et les recommandations à étudier d'AWS, d'Azure et de Google Cloud sur
   une ressource existante. Chaque constat n'est signalé qu'une fois. Destinataires et modèle : **Configuration >
   Notifications**, « FinOps - Under-used resources ».

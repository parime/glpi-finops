### Estimer le coût d'une demande avant de la déployer

Les données de cet exemple sont fictives. L'estimation se fait sur un ticket, un changement ou un projet.
Elle reste une estimation : elle n'est jamais ajoutée aux coûts, aux montants engagés ni aux budgets.

1. **Configuration > Plugins > FinOps**, onglet **Achats** : activer **Utiliser les
   estimations** et enregistrer. **Autoriser les prix publics d'Azure** est un choix séparé, facultatif.
2. Ouvrir le ticket « Nouveau serveur pour la paie », onglet **Estimation FinOps**.
3. Sous **Ajouter une ressource** : « Licence de paie », prix unitaire 120,50, prix par **Mois**, puis
   **Ajouter à l'estimation**. Pour un prix à l'heure, indiquer aussi les heures par mois : 730 pour une machine
   toujours allumée, environ 200 pour les heures de bureau.
4. Serveur Azure : sous **Rechercher un prix public Azure**, saisir la région `westeurope` et la taille
   `Standard_D2s_v5`, puis **Rechercher le prix**. Seuls la région, la taille et la devise partent chez
   Microsoft. Choisir la bonne ligne (avec ou sans Windows), puis **Ajouter à l'estimation**. Si Azure ne publie
   pas ce prix, l'écran le dit et rien n'est ajouté.
5. Serveur chez vous : sous **Machine virtuelle sur site**, choisir la plateforme et saisir les vCPU, la mémoire
   et le disque. Le prix vient de la grille de cette plateforme (Gestion > FinOps, virtualisation).
6. Projet Terraform : produire un fichier avec Infracost sur votre poste ou dans votre chaîne d'intégration, avec
   l'une des deux commandes affichées à l'écran, puis l'importer sous **Importer un fichier Infracost**. Un
   nouveau fichier remplace les lignes du précédent et garde les autres.
7. **Budget visé** : choisir un budget, puis **Comparer à ce budget**. L'écran montre ce qui resterait. Un
   budget FinOps mensuel est comparé à un mois d'estimation, un budget annuel à 12 mois.
8. Un bandeau **Cette estimation est trop basse** signale les prix inconnus ou incomplets : les compléter avec le
   crayon de la ligne.
9. **Exporter l'estimation (CSV)** pour la joindre à une validation.

Pour un projet, ouvrir **Outils > Projets**, le projet « Nouveau site », onglet **Estimation FinOps** : les étapes 3 à 9
sont les mêmes. L'encadré **Projet avec ses tickets et ses changements** apparaît dès qu'un ticket ou un changement lié
au projet, ou un ticket lié à une de ses tâches, a une estimation :

- chacun compte une seule fois, même lié à la fois au projet et à une tâche ;
- ne pas saisir la même ressource dans le projet et dans un de ses tickets : elle compterait deux fois ;
- **Total partiel** : votre profil ne peut pas lire certains tickets ou changements liés, leurs montants manquent ;
- le budget visé et l'export CSV portent sur les lignes du projet seulement ; les sous-projets ne sont pas compris.

Un modèle de projet n'a pas d'estimation. Un projet à la corbeille garde la sienne, en lecture seule.

Après le déploiement, lier le nouveau serveur au ticket, au changement ou au projet par son onglet **Éléments**. Dès que
FinOps a importé un mois complet de coûts pour lui, l'onglet compare l'estimation et le coût réel.

Les prix publics ne tiennent pas compte de vos remises, réservations ou licences déjà payées. Pour AWS et Google
Cloud, saisir le prix à la main ou importer un fichier Infracost.

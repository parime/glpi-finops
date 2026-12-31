### Connaître le coût des services conteneurisés

Il faut le plugin **Inventaire Docker** (0.33.0 ou plus), actif, et un profil qui peut lire ses services. FinOps lit ses
tables sans rien y écrire et n'ouvre aucune connexion à Portainer, Kubernetes ou Proxmox.

1. Dans l'Inventaire Docker, importer les services. Chaque hôte est rattaché à l'ordinateur de GLPI du même nom. Pour
   valoriser le surdimensionnement, cocher **Mesurer la consommation** sur la connexion.
2. Dans FinOps, onglet **Ressources**, rattacher la ressource facturée de chaque hôte à cet ordinateur.
3. **Gestion > FinOps > Coûts**, bouton **Services conteneurisés** : choisir un mois terminé. La page donne le coût de
   chaque service, la part surdimensionnée, puis les hôtes et ce qui n'y est pas réservé.
4. Lire **Services sans coût connu** : la raison dit quoi corriger (hôte sans coût, taille inconnue, aucune
   réservation...).

**Règles de calcul**

- Part d'un service = réservations de processeur et de mémoire x instances en cours / taille de l'hôte. Sans
  réservation, sa limite est utilisée, comme dans l'Inventaire Docker.
- Taille de l'hôte : celle facturée pour une machine sur site, sinon les processeurs (cœurs) et la mémoire de
  l'ordinateur dans GLPI.
- Machine sur site : processeur, mémoire et disque sont séparés d'après les prix actuels ; le disque n'est pas réparti.
  Autre hôte, ou prix absent : moitié processeur, moitié mémoire.
- Si les réservations dépassent la taille de l'hôte, son coût est réparti en proportion, jamais dépassé.
- Un hôte lu par plusieurs connexions n'est réparti qu'une fois.

Exemple : un hôte de 4 cœurs et 16 Go coûte 120 € par mois. Un service qui réserve 1 cœur et 2 Go y coûte
60 x 1/4 + 60 x 2/16 = 22,50 €.

**À savoir** : ce coût est déjà dans les coûts importés, il ne s'ajoute à aucun total. Les réservations du dernier
inventaire s'appliquent au mois choisi. Réduire une réservation ne baisse la facture que si l'hôte est réduit ensuite.
Un conteneur LXC de Proxmox VE est une machine avec son propre coût : il n'est pas listé ici.

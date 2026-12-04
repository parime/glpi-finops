### Added

- **Ticket proposé pour un budget en dépassement** (issue #9). Sur la fiche d'un budget dépassé, au
  seuil d'alerte ou en risque, le bouton **Créer un ticket** crée, seulement sur ce clic, un ticket
  prérempli (niveau, période, montant, consommé, projection, lien vers le budget) dans l'entité du
  budget, avec l'utilisateur comme demandeur et le responsable du budget en observateur, puis l'ouvre
  pour le compléter. Le même bouton existe sur chaque ligne de l'**Historique des alertes**. Aucun
  ticket n'est créé par la tâche automatique. Un ticket encore ouvert pour le même budget et la même
  période est réutilisé. La fiche du budget liste ses **tickets** (statut, période, alerte), la liste
  des budgets signale les tickets ouverts, et le ticket reçoit un onglet **FinOps** vers le budget
  relié. Droit requis : lire le budget et créer des tickets.

### Added

- **Ressources sous-utilisées** (issue #8) : Gestion > FinOps > Optimisation. Le plugin ne détecte
  que ce que les données importées permettent, recalculé à chaque affichage sur les ressources
  encore facturées (vues dans les coûts depuis moins de 45 jours) : **VM arrêtée mais facturée**
  (état `power` lu par Sangfor SCP, ou étiquette `power=off` d'un fichier CSV), **disque non
  attaché** et **adresse IP réservée non utilisée** (étiquette `attached=no` ou
  `state=unattached`), **facturée sans usage** (étiquette `usage` à 0 sur toute la fenêtre),
  **CPU faible** (moyenne de l'étiquette `cpu_avg` sous le seuil sur N jours). Le bloc « Ce que vos
  données permettent de mesurer » indique, pour chaque constat, combien de ressources portent la
  donnée ou « Non mesurable : aucune donnée », et liste ce qui n'est jamais mesurable avec les
  sources actuelles (mémoire, réseau, CPU des VM Sangfor, état des ressources OVHcloud).
- Pour chaque constat : coût mensuel (30 derniers jours connus), **économie estimée** (tout le coût,
  ou la part réglable d'un redimensionnement pour le CPU faible) et action proposée. Rien n'est
  arrêté ni supprimé : **Créer un ticket** crée, sur clic seulement, un ticket prérempli dans
  l'entité de la ressource (demandeur, propriétaire de l'étiquette `owner` en observateur), relié à
  la ressource, avec un onglet « Optimisation FinOps » ; un ticket encore ouvert pour la même
  ressource et le même constat est réutilisé. **Marquer comme justifiée** demande une raison et une
  date de revue : le constat quitte la liste jusqu'à cette date puis revient « À revoir ». Droits :
  lecture avec le droit de lecture du plugin, justification avec le droit de modification, ticket
  avec le droit de créer des tickets ; ressources limitées aux entités de la session.
- Configuration > Plugins > FinOps, onglet Général : **Seuil de CPU faible** (5 %), **Fenêtre
  d'observation** (14 jours) et **Économie estimée d'une taille plus petite** (50 %).

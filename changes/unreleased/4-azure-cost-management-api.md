### Added

- **Lecture des coûts Azure par l'API Cost Management** (issue #4, seconde phase). Onglet **Sources
  de coûts** de la configuration : abonnements Azure lus avec un principal de service de Microsoft
  Entra ID (ID de l'annuaire, ID d'application, secret client chiffré par GLPI et jamais réaffiché),
  marche à suivre pour lui donner le rôle en lecture seule **Cost Management Reader**, bouton
  **Tester la connexion**. Page **Import** : **Lire maintenant** demande un rapport Cost Details par
  mois terminé (coût réel ou amorti), avec les mêmes colonnes que l'export Azure déjà importé en
  fichier. Mode asynchrone de l'API respecté : un rapport encore en préparation est repris plus tard
  à son adresse de suivi, sans être redemandé, après l'attente indiquée par Azure. Un mois lu ne
  l'est plus jamais, un mois déjà importé d'un fichier pour le même abonnement est écarté, et le
  nombre d'appels par lecture est borné (20 par défaut). Tâche planifiée `azurecostdetails`
  facultative, désactivée à l'installation, pour les abonnements cochés. Faux Entra ID et faux Cost
  Management de test bâtis sur la documentation de Microsoft Learn.

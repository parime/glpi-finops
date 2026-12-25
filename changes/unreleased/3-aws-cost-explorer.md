### Added

- **Lecture des coûts AWS par l'API Cost Explorer** (issue #3, seconde phase). Onglet **Sources de
  coûts** de la configuration : comptes AWS avec identifiant de clé d'accès et clé secrète chiffrés
  par GLPI (jamais réaffichés), modèle de stratégie IAM limitée à `ce:GetCostAndUsage`, bouton
  **Tester la connexion** (un seul appel). Page **Import** : **Lire maintenant** importe les coûts
  quotidiens non mixés (`UnblendedCost`) par compte AWS et par service, sous le fournisseur `aws`
  comme le fichier CUR. Seuls les jours qu'AWS donne définitifs sont importés, sans doublon ; un
  mois déjà importé d'un fichier CUR pour le même compte AWS est écarté. Chaque appel étant facturé
  0,01 USD par AWS, une lecture ne redemande que les jours pas encore lus et s'arrête au nombre
  d'appels réglé (5 par défaut, 20 au plus). Tâche planifiée `awscostexplorer` facultative,
  désactivée à l'installation, pour les comptes cochés. Signature AWS SigV4 écrite en PHP, sans SDK,
  vérifiée sur les vecteurs officiels de la suite de tests d'AWS ; faux Cost Explorer de test bâti
  sur la référence de l'API GetCostAndUsage.

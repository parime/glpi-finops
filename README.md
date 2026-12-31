# FinOps pour GLPI

[![Licence: GPLv3](https://img.shields.io/badge/licence-GPLv3-blue)](LICENSE) [![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4)](composer.json) [![GLPI 11 | 12](https://img.shields.io/badge/GLPI-11%20%7C%2012-green)](setup.php) [![CI](https://img.shields.io/github/actions/workflow/status/parime/glpi-finops/ci.yml?branch=dev&label=CI)](https://github.com/parime/glpi-finops/actions/workflows/ci.yml) [![Version](https://img.shields.io/github/v/release/parime/glpi-finops?label=version)](https://github.com/parime/glpi-finops/releases/latest) [![Téléchargements](https://img.shields.io/github/downloads/parime/glpi-finops/total?label=t%C3%A9l%C3%A9chargements)](https://github.com/parime/glpi-finops/releases) [![PHPStan niveau 6](https://img.shields.io/badge/PHPStan-niveau%206-brightgreen)](phpstan.neon) [![Barrière qualité](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-finops&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=parime_glpi-finops) [![Couverture](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-finops&metric=coverage)](https://sonarcloud.io/summary/new_code?id=parime_glpi-finops) [![Sécurité](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-finops&metric=security_rating)](https://sonarcloud.io/summary/new_code?id=parime_glpi-finops) [![Fiabilité](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-finops&metric=reliability_rating)](https://sonarcloud.io/summary/new_code?id=parime_glpi-finops) [![Maintenabilité](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-finops&metric=sqale_rating)](https://sonarcloud.io/summary/new_code?id=parime_glpi-finops) [![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/parime/glpi-finops/badge)](https://scorecard.dev/viewer/?uri=github.com/parime/glpi-finops)

[🇬🇧 English](README.en.md)

**Voyez ce que coûtent vraiment votre cloud et votre virtualisation, par actif GLPI, entité et
centre de coût.** Les factures du cloud vivent souvent hors du parc : personne ne sait à quel
serveur, quelle application ou quel service se rattache une ligne de coût. FinOps ramène ces coûts
dans GLPI et les relie aux actifs qu'ils financent.

## Présentation

**Tous vos fournisseurs au même endroit**

- **Imports** des rapports AWS Cost and Usage (CUR), des exports Azure Cost Management, de l'export
  de facturation Google Cloud, des fichiers FOCUS et d'un format CSV générique : aperçu avant écriture, réimport sans doublon, journal des
  imports.
- **Import planifié**, désactivé par défaut : les nouveaux fichiers d'un dossier du serveur, d'un stockage S3
  (Amazon et compatibles) ou d'un conteneur Azure Blob, lus une seule fois et jamais modifiés.
- **Connexions directes en lecture seule** : AWS Cost Explorer (coûts quotidiens par compte et par
  service, appels payants bornés), API Azure Cost Management (détail des coûts d'un abonnement, un
  rapport par mois terminé, principal de service en lecture seule), Google Cloud
  (export de facturation lu dans BigQuery, volume estimé puis borné), OVHcloud (factures et consommation Public Cloud),
  Scaleway (consommation mensuelle par projet et catégorie de produit),
  OUTSCALE (consommation mensuelle par ressource),
  IA générative (coûts OpenAI et Anthropic par projet, modèle et clé d'API) et Sangfor SCP
  (machines virtuelles chiffrées selon votre grille de prix).
- **Virtualisation sur site** : coût par machine et par jour sous Proxmox VE et VMware vSphere (API en lecture
  seule) et Hyper-V (fichier CSV produit par PowerShell), d'après vos prix par plateforme, cluster ou hôte.
- **Kubernetes** : le coût d'un cluster par namespace et par charge de travail, lu dans OpenCost, avec la
  capacité inutilisée à part. Il répartit le coût des nœuds déjà importé, sans jamais gonfler un total.
- **Services conteneurisés** : avec le plugin Inventaire Docker, le coût de chaque service d'après celui de son
  hôte, et ce qu'il réserve au-delà de sa consommation mesurée, en devise.
- **Empreinte carbone** à côté des coûts (désactivée par défaut) : chiffres d'AWS, d'Azure et de Google Cloud importés,
  estimation facultative et étiquetée comme telle, part des coûts sans donnée toujours affichée.
- **Licences Microsoft 365** achetées, attribuées et inutilisées (Microsoft Graph, lecture seule) :
  économie mensuelle estimée et ticket de revue ; aucun nom enregistré, rien d'ajouté aux totaux.
- **Contrats et licences de GLPI** à côté des coûts importés, répartis dans le temps : désactivé par
  défaut, compté sur décision pour ne jamais additionner deux fois la même facture.
- **Dépendance aux fournisseurs** : part de chacun dans la dépense, fournisseurs de GLPI reliés et, avec
  GRC Manager, criticité, risques et coût des processus métier.
- **Coût des applications** : serveurs, conteneurs, contrats et licences de chaque application de GLPI, sans
  rien compter deux fois ; ce qui n'a pas de coût connu est signalé.
- **Coûts par fournisseur et par mois**, une table par devise. Avec une devise de référence et vos taux
  mensuels, un total converti s'ajoute à côté des montants d'origine ; sans eux, deux devises ne
  s'additionnent jamais.
- **Réservations et plans d'économies** : utilisation, couverture et échéances lues dans les exports AWS,
  Azure et FOCUS, avec création du contrat GLPI en un clic ; une donnée absente de l'export est dite.

**Des coûts reliés à vos actifs**

- **Rattachement assisté** d'une ressource (instance, VM, disque, base) à un ordinateur, une
  application ou un matériel réseau de GLPI, avec la règle qui l'a trouvé ; onglet « FinOps » sur
  l'actif.
- **Machines absentes du parc** : les machines virtuelles facturées que GLPI ne connaît pas, à créer en
  ordinateurs après un aperçu, déjà rattachées à leurs coûts.
- **Étiquetage obligatoire** (propriétaire, centre de coût, environnement) : taux de conformité et
  ressources sans propriétaire connu.

**Piloter et répartir** (Gestion > FinOps)

- **Coûts unitaires** : coût par utilisateur, poste, ticket résolu ou métrique métier, mois par
  mois, avec alertes facultatives.
- **Vues enregistrées** : filtres et regroupement gardés, partagés avec un groupe, envoyés chaque semaine
  ou chaque mois par notification GLPI, chacun avec ses droits.
- **Coûts du support** : coûts et temps des tickets par entité, technicien ou catégorie, relevé mensuel
  du temps passé par client, valorisé, exportable et figé à la clôture.
- **Budgets** par entité, fournisseur, compte, centre de coût ou étiquette : seuils d'alerte,
  projection de fin de période, notifications, ticket proposé en cas de dépassement.
- **Commandes** imputées aux budgets GLPI ou FinOps, sur activation : réceptions, factures, demande d'achat
  par ticket, montant engagé et disponible, sans compter deux fois ce qui est commandé puis facturé.
- **Estimation avant déploiement** sur un ticket, un changement ou un projet (avec le total de ses tickets et
  changements), sur activation : lignes saisies, fichier Infracost, prix publics d'Azure ou grille sur site,
  reste sur le budget visé, puis comparaison au coût réel.
- **Anomalies de coût** par fournisseur et par service, méthode expliquée à l'écran.
- **Prévisions et tendances** : projection de fin de mois, prévision à trois mois avec fourchette.
- **Étiquettes virtuelles** : vos règles complètent ou regroupent les étiquettes du fournisseur, avec aperçu,
  sans rien modifier chez lui ni dans les coûts importés.
- **Showback et chargeback** : répartition par entité, centre de coût ou étiquette, règles de
  refacturation avec coûts partagés, **export comptable** et mois clos figés.
- **Ressources sous-utilisées** : VM arrêtées mais facturées, disques non attachés, adresses IP
  réservées inutilisées, CPU faible, avec un ticket de revue et, sur activation, une alerte par notification.
- **Cartes du tableau de bord** de GLPI.

Feuille de route : [issues du dépôt](https://github.com/parime/glpi-finops/issues).

## Principes

- **Lecture seule** vers les fournisseurs et les hyperviseurs : le plugin lit, il n'arrête, ne
  supprime ni ne modifie rien chez eux.
- **Rien ne change tout seul dans GLPI** : le plugin propose, un humain valide.
- **Entités respectées** : chaque ligne appartient à l'entité choisie à l'import ; chacun ne voit que
  les entités de sa session.
- **Aucun appel sortant** sans réglage explicite d'un administrateur ; secrets chiffrés.
- Réglages dans la page du plugin seulement, une seule entrée de menu (Gestion > FinOps).

Le plugin suit la [charte commune des plugins](https://github.com/parime/glpi-plugin-template/blob/main/CHARTE.md).

## Compatibilité

- GLPI 11 et 12 (un seul code source, voir `src/Compat/`).
- PHP 8.2 à 8.5 (GLPI 12 : 8.3 à 8.5).

## Installation

1. Télécharger l'archive de la dernière version (onglet *Releases*) et l'extraire dans `plugins/` :
   le dossier doit s'appeler `finops`.
2. Configuration > Plugins : installer puis activer **FinOps**.
3. Les profils qui modifient la configuration de GLPI reçoivent tous les droits du plugin ; les
   autres se règlent dans Administration > Profils > onglet **FinOps**.

## Utilisation

- **Configuration > Plugins > FinOps** : version installée et dernière version publiée sur GitHub,
  devise par défaut, taille maximale d'un fichier, sources de coûts disponibles.
- **Gestion > FinOps** : coûts, prévisions, ressources, budgets, anomalies, répartition, optimisation, import.

Le tutoriel pas à pas est assemblé dans `docs/TUTORIAL.md` à chaque version, à partir de
`docs/tutorial/`.

**Sauvegarde des données** : avant une désinstallation et avant chaque mise à jour, le plugin
sauvegarde ses données sous `files/_plugins/finops/backups/` (si la sauvegarde échoue, rien n'est
supprimé ni migré ; les clés des fournisseurs restent chiffrées). Restauration en console, toujours
simulée d'abord : `php bin/console plugins:finops:backup:restore <fichier> [--apply]`. Détails,
retour arrière après une mise à jour ratée et conservation : étape « Sauvegarder et restaurer les
données du plugin » du tutoriel (`docs/tutorial/fr/0110-backup-restore.md`).

## Documentation

- [API de lecture des coûts](docs/cost-api.md) pour les autres plugins.
- [Déclaration d'accessibilité](docs/ACCESSIBILITY.md) : ce qui est vérifié, ce qui ne l'est pas.
- [CHANGELOG.md](CHANGELOG.md) : évolutions par version.
- [CONTRIBUTING.md](CONTRIBUTING.md) : contribuer, et ajouter une fonctionnalité sans conflit.
- [SECURITY.md](SECURITY.md) : signaler une vulnérabilité.
- [Charte commune des plugins](https://github.com/parime/glpi-plugin-template/blob/main/CHARTE.md).

## Réutilisation et citation

Ce plugin est sous **GPL-3.0-or-later**. Toute copie ou adaptation, même d'un seul fichier, garde
l'en-tête de licence de chaque fichier et le fichier `NOTICE`, reste sous GPL avec son code source,
et indique les modifications. Pour citer le projet, voir `CITATION.cff`.

## Licence

GNU General Public License v3.0 ou ultérieure : voir [LICENSE](LICENSE).

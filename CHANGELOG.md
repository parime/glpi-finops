# Changelog

Toutes les évolutions notables de ce projet sont consignées ici.

Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/), et ce projet adhère au
[Semantic Versioning](https://semver.org/lang/fr/). Les entrées à publier sont dans
`changes/unreleased/` (une par PR), rangées ici à la publication.

## [Unreleased]

## [0.33.0] - 2027-01-01

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Changed

- **Formulaires de connexion** : les champs confidentiels (clés, jetons, mots de passe) sont à saisir de nouveau après
  un refus.
- **Question avant chaque suppression**. Onze boutons retiraient une donnée dès le clic : destinataire d'une vue de coûts,
  lien entre un fournisseur d'hébergement et une fiche Fournisseur, ligne d'un chiffrage ou d'une commande, lien d'une
  ressource avec le parc, valeur d'un coût unitaire, jeu de facteurs d'émission, taux horaires, frais et tarif propre à
  un serveur. Une question précise maintenant ce qui part et, quand c'est utile, ce qui reste. Un test refuse tout
  nouveau bouton de suppression sans question.

## [0.32.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Changed

- **Montants et mois lisibles** : les montants suivent le format de nombre choisi dans les préférences GLPI, et les
  mois s'écrivent en clair (« décembre 2026 ») dans la langue de la personne. Les exports, les PDF, les tickets et les
  notifications gardent leur écriture actuelle.
- **Import de fichiers** : les noms de colonnes français usuels sont acceptés, avec ou sans accent (« Fournisseur »,
  « Montant », « Devise »). Un nom anglais l'emporte toujours : les fichiers déjà importés se lisent comme avant. Un
  fichier où rien ne permet de choisir le coût, la date, le fournisseur ou la devise (« Coût » à côté de « Montant »)
  est refusé, avec un message qui nomme les colonnes.
- **Réception d'une commande** : la quantité qui reste à recevoir est proposée ; rien n'est enregistré avant validation.
- **Coûts** : les sous-pages sont réunies en trois groupes, « Suivre les coûts », « Coûts par usage » et « Fournisseurs
  et environnement ». En lecture seule, l'aide n'invite plus à importer.
- **Budgets et coûts unitaires** : le formulaire montre d'abord l'indispensable, le reste est dans « Autres réglages ».
  Les fournisseurs, comptes, centres de coût et étiquettes connus sont proposés, et une autre valeur reste acceptée.

## [0.31.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Changed

- **Prise en main** : les écrans s'adressent aussi à une personne qui ne connaît ni le cloud ni la comptabilité.
  - **Coûts** : le coût du mois en cours est affiché en tête et le mois en cours est signalé dans le tableau. Sans
    coût, la page propose d'importer un fichier ou de connecter un fournisseur, ou dit à qui s'adresser.
  - **Import** : seules les sources réglées ont leur carte, les autres tiennent dans un encadré qui mène à leur
    réglage. Un exemple de fichier est donné, et l'aperçu n'affiche plus que ce qu'il faut confirmer.
  - **Réglages, onglet Sources de coûts** : un bloc repliable par fournisseur, ouvert depuis la liste, qui indique
    ce qui est déjà réglé. Après un enregistrement ou un essai, on revient sur le bon bloc.
  - **Anomalies, Prévisions, Optimisation** : les résultats d'abord, la méthode de calcul dans un bloc à ouvrir.
  - **Ressources** : l'actif rattaché est visible sans faire défiler le tableau à 1280 pixels.
  - **Sous-pages** : un même lien de retour vers la page d'où elles s'ouvrent.
  - **Export comptable** : un rappel indique que le mois en cours n'est pas complet.
  - Libellés plus simples (« Consommation par destinataire », « Dans le budget », « Tarif horaire », « Devise »).

### Fixed

- **Import** : un fichier vide est annoncé comme vide, et non plus comme « n'est pas un fichier texte » ; le message
  des colonnes manquantes dit où trouver les noms acceptés.
- **Sources de coûts** : Hyper-V est annoncé comme un dépôt de fichier, ce qu'il est, et non comme une API.
- **Petits écrans** : à 320 pixels, les tableaux de l'import et des sources de coûts ne font plus défiler toute la page.

## [0.30.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Déclaration d'accessibilité** (issue #272) : `docs/ACCESSIBILITY.md` et `docs/ACCESSIBILITY.en.md` disent ce qui a
  été vérifié sur les écrans du plugin, ce qui ne l'a pas été et les défauts connus.
  *Accessibility statement: what was checked, what was not, and the known defects.*

### Fixed

- **Accessibilité des écrans** (issue #272, niveau AA visé) : un champ refusé affiche son erreur juste dessous, et un
  lecteur d'écran la lit avec le champ, comme les textes d'aide. Les explications des infobulles s'affichent aussi au
  clavier. Sur un écran de 320 px, les boutons passent à la ligne au lieu de dépasser, et les tableaux larges défilent
  au clavier. Boutons orange et montants colorés sont lisibles avec toutes les palettes.
  *Input errors are written under their field and read with it, tooltips also show from the keyboard, nothing overflows
  at 320 px, and orange buttons and coloured amounts are readable with every palette.*

## [0.29.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Machines inactives ou trop grandes de Google Cloud** (issue #263), désactivé par défaut : lecture seule des
  recommandations de Google (Recommender), avec l'économie estimée, dans **Gestion > FinOps > Optimisation >
  Recommandations des fournisseurs**. Même suivi que pour AWS et Azure, lien avec les coûts et l'actif de GLPI,
  et prise en compte par l'alerte sur les ressources sous-utilisées. Case, zones et projets dans
  **Configuration > Plugins > FinOps**, onglet **Sources de coûts** ; un rôle Google de plus, en lecture seule.

## [0.28.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Machines facturées absentes du parc** (issue #261) : **Gestion > FinOps > Ressources**, bouton **Machines
  absentes de GLPI**. Les machines virtuelles vues dans les coûts des 45 derniers jours (AWS, Azure, Google Cloud,
  OVHcloud, OUTSCALE, Sangfor, Proxmox VE, Hyper-V, vSphere), sans actif rattaché ni ressemblant, avec leur
  coût du dernier mois. Celles que vous cochez deviennent des ordinateurs de GLPI, dans la bonne entité et
  rattachés à leurs coûts. Rien n'est créé sans confirmation.

- **Alerte sur les ressources sous-utilisées** (issue #262), désactivée par défaut : une notification GLPI par
  entité et par jour au plus, avec les nouveaux constats de la page **Optimisation** et les recommandations à
  étudier d'AWS et d'Azure sur une ressource existante. Chaque constat n'est signalé qu'une fois. Case dans
  **Configuration > Plugins > FinOps**, onglet **Général** ; destinataires dans **Configuration > Notifications**.

## [0.27.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Estimation du coût avant déploiement** (issue #170), désactivée par défaut : **Configuration > Plugins > FinOps >
  Achats**, puis onglet **Estimation FinOps** d'un ticket, d'un changement ou d'un projet.
  - **Lignes** : ressource, quantité, prix mensuel ou horaire, durée ; total par mois et sur 12 mois, dans la devise de
    référence avec les taux de change saisis.
  - **Budget visé** : ce qui resterait après l'estimation. Une estimation n'est jamais ajoutée au réalisé, à l'engagé ni
    au budget.
  - **Import d'un fichier JSON d'Infracost** (toute l'infrastructure ou seulement ce que le changement ajoute). GLPI
    n'exécute pas Infracost et n'appelle pas son service.
  - **Prix publics d'Azure** sur clic, après une autorisation séparée : seuls la région, la taille et la devise sont
    envoyés à Microsoft. Le prix est daté ; un prix introuvable est dit, jamais deviné.
  - **Machine virtuelle sur site** : prix repris de la grille de la plateforme de virtualisation.
  - **Estimation et coût réel** côte à côte quand des éléments liés au ticket, au changement ou au projet ont des
    coûts importés.
  - **Export CSV**, au format de l'export comptable.

- **Estimation d'un projet** (issue #170) : l'onglet **Estimation FinOps** d'un projet a ses propres lignes et le total
  avec les tickets et changements liés au projet ou à ses tâches. Chacun compte une seule fois, dans une devise commune.
  Si le profil ne peut pas lire l'un d'eux, le total est annoncé comme partiel.

- **Empreinte carbone à côté des coûts** (issue #21), en kg CO2e : **Gestion > FinOps > Coûts**, bouton **Carbone**, par
  mois, fournisseur, service, région ou application, avec export CSV. Désactivée par défaut : **Configuration > Plugins >
  FinOps**, onglet **Général**.
  - **Chiffres des fournisseurs** : import des fichiers d'AWS (Data Exports), d'Azure (Carbon optimization, rapport par
    ressource) et de Google Cloud (Carbon Footprint). Aperçu avant import, correction sans doublon, mois clos inchangés.
    Selon le fournisseur, chiffre fondé sur le marché ou sur le lieu, scopes 1, 2 et 3.
  - **Estimation facultative** quand le fournisseur ne donne rien : montant dépensé x facteur d'émission. Le plugin
    fournit un facteur public de l'agence américaine de l'environnement (EPA), et accepte votre propre jeu de facteurs,
    daté et versionné. Un mois clos garde le jeu de sa clôture.
  - Une estimation porte toujours son étiquette, sa méthode et sa source ; elle n'est jamais additionnée aux chiffres
    des fournisseurs. La part des coûts sans donnée carbone est toujours affichée, avec sa raison.

- **Source OUTSCALE** (issue #28) : consommation mensuelle d'un compte OUTSCALE par ressource, lue par l'action
  `ReadConsumptionAccount`, en lecture seule.
  - **Réglages** : Configuration > Plugins > FinOps, onglet Sources de coûts, carte Comptes OUTSCALE. Région choisie
    dans la liste officielle, clés chiffrées et jamais réaffichées, test de connexion, comptes liés en option.
  - **Lecture** : Gestion > FinOps > Import, carte Lire depuis OUTSCALE, sur clic. Le mois en cours est corrigé à
    chaque lecture, sans doublon ; un mois clos ne change jamais.
  - Seuls les prix donnés par OUTSCALE sont importés : une ligne sans prix est signalée, jamais estimée. Sans
    monnaie, rien n'est importé.
  - Construite d'après la documentation officielle, pas encore essayée avec un vrai compte.

### Changed

- Les formulaires et la carte de lecture de Scaleway partagent leur code avec ceux d'OUTSCALE, sans changement
  visible.

### Fixed

- **Textes illisibles dans les palettes sombres de GLPI** (#251). Aide des formulaires, textes et boutons de
  couleur, étiquettes et fonds clairs des écrans du plugin suivent maintenant le thème, en palette sombre
  comme en palette claire. Les écrans de GLPI ne sont pas modifiés.

## [0.26.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Coût des services conteneurisés** (issue #13), avec le plugin Inventaire Docker 0.33.0 ou plus : **Gestion >
  FinOps > Coûts**, bouton **Services conteneurisés**, et lien depuis la ressource ou l'ordinateur d'un hôte. Le coût
  d'un hôte (Swarm, Kubernetes, Docker autonome) est réparti selon ce que chaque service réserve, rapporté à la taille
  de l'hôte. Ce coût est déjà dans les coûts importés : aucun total ne change. Aucun réglage, lecture seule.
  - **Surdimensionnement en devise** : pour les services que l'Inventaire Docker juge surdimensionnés, coût de ce
    qu'ils réservent au-delà de la plus haute consommation mesurée.
  - **Hôtes** : coût réparti, non réservé, disque et jours sans coût. Une machine sur site est séparée entre
    processeur, mémoire et disque d'après ses prix.
  - **Environnements** : une recette qui réserve plus que la production est signalée.
  - Hôte non rattaché, sans coût ou de taille inconnue, service sans réservation : signalés, jamais estimés.

- **Commandes imputées aux budgets** (issue #140), désactivées par défaut : **Configuration > Plugins > FinOps >
  Commandes**, puis **Gestion > FinOps > Budgets > Commandes**.
  - **Commande** : fournisseur GLPI, lignes (quantité, prix unitaire, taxe), budget GLPI ou budget FinOps visé, devis et
    factures joints par l'onglet Documents, statuts de brouillon à soldée, historique GLPI.
  - **Réceptions** par ligne et par quantité. Les ordinateurs, écrans et autres matériels reçus peuvent être créés dans
    GLPI, seulement sur confirmation et avec le droit GLPI de créer ce type ; leur onglet Gestion est rempli.
  - **Factures** rapprochées de la commande, avec l'écart entre facturé et commandé.
  - **Budget** : montant initial, réalisé, engagé et disponible, sur la commande, dans la liste et dans l'onglet FinOps
    du budget GLPI. Un montant commandé puis facturé, ou un matériel issu d'une commande, n'est compté qu'une fois.
  - **Alerte « Budget dépassé par les commandes »** pour les budgets FinOps, par les notifications GLPI.
  - **Demande d'achat** facultative : un ticket GLPI avec sa validation native ; la commande n'est approuvable qu'une
    fois la demande accordée, dans la limite du montant accordé. Un réglage la rend obligatoire.
  - **Export CSV** des commandes, des lignes et des factures, au format de l'export comptable.
  - Une autre devise n'est convertie qu'avec les taux de change saisis ; un mois clos n'accepte plus de facture.

### Changed

- Contrôles communs de l'intégration continue en version 1.20.0 (glpi-plugin-security).

### Fixed

- Sous GLPI 12, le nom du responsable d'un budget, d'une étiquette ou d'un forfait mène de nouveau à la fiche de son
  compte pour les personnes autorisées, sans attendre la ressaisie du mot de passe (la fiche la demande toujours).

## [0.25.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Coût des machines virtuelles sur site** (issue #10), une ligne par machine et par jour lu, calculée d'après
  les vCPU, la mémoire et le disque alloués et vos prix (plateforme, cluster ou hôte). Désactivé tant qu'aucune
  plateforme n'est ajoutée (**Configuration > Plugins > FinOps**, onglet **Sources de coûts**).
  - **Proxmox VE** : machines virtuelles et conteneurs LXC lus par l'API avec un jeton en lecture seule.
  - **Hyper-V** : fichier CSV produit par une commande PowerShell donnée sur la page d'import.
  - **VMware vSphere** (vCenter 7.0 ou plus) : API en lecture seule, ou fichier CSV produit par PowerCLI.
- Un jour sans lecture est annoncé et n'a pas de coût ; un prix absent est signalé, jamais compté à zéro ; une
  machine éteinte ne coûte que son disque ; un mois clos ne change pas (issue #10).
- Chaque machine est proposée au rattachement à son ordinateur dans GLPI, par son UUID puis par son nom.

- **Import planifié depuis un dossier ou un stockage objet** (issue #24) : GLPI lit lui-même les nouveaux
  fichiers de coûts d'un dossier du serveur, d'un stockage **S3** (Amazon et compatibles) ou d'un conteneur
  **Azure Blob**, avec les mêmes contrôles que l'import manuel. Réglage dans **Configuration > Plugins >
  FinOps**, onglet **Sources de coûts** ; résultats et bouton **Lire maintenant** dans **Gestion > FinOps >
  Import**.
  - Désactivé par défaut : l'action automatique **costfiles** est à activer par un administrateur.
  - Un fichier n'est lu qu'une fois ; un fichier refusé est signalé une fois, avec sa raison.
  - Un fichier remplacé dont des lignes déjà importées ont changé est mis de côté, pour ne rien compter deux
    fois.
  - Rien n'est modifié ni supprimé à la source. Les dossiers permis se règlent sur le serveur
    (`PLUGIN_FINOPS_IMPORT_DIRS`).

### Changed

- **Vues enregistrées** : liens soulignés, pastilles pour le partage et la fréquence d'envoi, et une
  explication quand la liste est vide.

### Fixed

- **Sangfor SCP** : un certificat non reconnu est annoncé comme tel, et non plus comme une plateforme injoignable.

## [0.24.0] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Réservations et plans d'économies** (issue #20) : **Gestion > FinOps > Optimisation > Engagements** montre,
  mois par mois, l'utilisation de chaque engagement, la couverture de l'usage par service et les échéances, à
  partir des exports AWS (Cost and Usage Report), Azure et FOCUS importés.
  - Une donnée absente de l'export est annoncée comme telle, jamais affichée à 0 %. Seul l'export AWS donne
    la date de fin.
  - Un bouton crée le contrat GLPI qui porte l'échéance ; rien n'est créé sans ce clic.
  - Les fichiers importés avant cette version sont à supprimer du journal des imports, puis à réimporter.

- **Total converti dans une devise de référence** (issue #25) : avec une devise choisie dans la configuration
  du plugin et des taux mensuels saisis ou importés en CSV (**Gestion > FinOps > Import**), les pages **Coûts**,
  **Contrats et licences** et **Coût des applications** affichent un total converti à côté des montants
  d'origine, avec les taux utilisés et leur mois.
  - Sans devise de référence, rien ne change : deux devises ne s'additionnent jamais.
  - Un taux manquant n'est jamais remplacé par celui d'un autre mois : le montant n'est pas converti et le
    total est marqué partiel.
  - Les taux d'un mois clos ne changent plus tant que le mois n'est pas rouvert.
  - Rien n'est cherché sur Internet.

- **Coûts Google Cloud** (issue #5), désactivés tant qu'aucune connexion n'est réglée. L'export de facturation
  standard ou détaillé est lu dans BigQuery avec un compte de service en lecture seule (**Configuration >
  Plugins > FinOps**, onglet **Sources de coûts**), ou déposé en CSV à partir de la requête donnée sur la page
  d'import. Crédits, remises, taxes et ajustements compris, dans le mois de leur facture.
- **Volume lu dans BigQuery maîtrisé** (issue #5) : il est estimé gratuitement avant toute lecture, et une
  requête qui dépasserait le plafond réglé (10 Gio au départ) est refusée avant d'être facturée.
- Les **lignes tardives** de Google corrigent les montants déjà importés, sans doublon ni changement d'un mois
  clos (issue #5) ; l'aperçu d'un fichier annonce ces corrections et leur montant.

### Fixed

- Sur GLPI 12, les encadrés d'aide des sources de coûts (AWS, Azure, OVHcloud, Scaleway, Sangfor SCP et IA)
  ne s'affichent plus en colonnes étroites.

## [0.23.0] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Coûts de ticket écrits à partir des forfaits de temps** (issue #156), désactivés par défaut
  (onglet **Support** de la configuration du plugin). Un bouton de la fiche du forfait écrit le temps décompté
  dans l'onglet **Coûts** des tickets : un coût par mois et par tarif, mis à jour sans doublon à chaque
  nouvelle écriture, et retirable. Un coût saisi ou modifié à la main n'est jamais touché, et un ticket qui
  porte déjà un tel coût avec une durée est laissé tel quel. La répartition ne compte pas ces coûts une
  seconde fois quand le contrat du forfait est déjà compté.
- **Frais forfaitaires** (issue #156) : déplacement, mise en route ou autre montant daté, saisi dans
  **Coûts > Temps passé par client**. Ils s'ajoutent au montant à facturer, au relevé PDF avec montants et
  à l'export comptable du relevé, et ne changent plus une fois le mois clos.
- **Tickets hors contrat** (issue #156), dans **Coûts > Coûts du support** : les tickets dont le temps n'est
  couvert par aucun forfait, avec la raison, les heures et les forfaits qui pourraient convenir. Export CSV.

- **Tarifs d'un forfait de temps par catégorie de tâche** (issue #156), dans la fiche du forfait
  (**Gestion > FinOps > Budgets > Forfaits de temps**), chacun à partir d'une date : une tâche garde le
  tarif en vigueur le jour où elle a été faite, une sous-catégorie sans tarif suit sa catégorie parente,
  et le taux horaire du forfait s'applique aux autres. La valeur consommée est détaillée par tarif, avec
  la règle d'arrondi à l'écran.
- **Relevé du temps passé en PDF** (issue #156), à remettre au client depuis **Coûts > Temps passé par
  client** : une partie par entité, avec le solde de ses forfaits à la fin du mois et ses tâches, sans nom
  de technicien ; tarifs et montants seulement dans la variante prévue pour cela. Clore le mois garde
  aussi ces soldes et le nom du client : le relevé d'un mois clos ne change plus.
- **Vue client des forfaits de temps** (issue #156), en lecture seule dans l'interface simplifiée :
  solde, tâches des tickets que la personne peut lire et mois clos de son entité, sans tarif ni montant.
  Désactivée par défaut : elle s'ouvre avec un droit à part, dans l'onglet FinOps du profil des clients.

- **Coût des applications** (issue #16) : un onglet **Coût** sur chaque application de GLPI additionne les
  coûts importés de ses éléments, ses conteneurs, ses contrats et ses licences, par nature et par mois, sur
  les 12 derniers mois terminés. **Gestion > FinOps > Coûts > Coût des applications** donne le total de
  chacune, une table par monnaie.
  - Chaque coût n'est compté qu'une fois : ce que partagent plusieurs éléments ou applications est divisé en
    parts égales entre eux. Une licence couverte par son contrat, un contrat dont la facture est déjà importée
    ou un nœud Kubernetes dont le coût est réparti ne s'ajoutent pas une seconde fois.
  - Un élément sans coût connu est signalé, jamais compté à zéro sans le dire. Le total indique s'il est
    partiel pour la personne qui le regarde.
  - Si GRC Manager est actif, les processus métier qui dépendent de l'application s'affichent à côté.

### Changed

- La fiche d'un forfait, l'onglet du contrat et le relevé disent clairement qu'un forfait posé sur le contrat
  d'une entité parente ne vaut pas de lui-même pour les entités filles (issue #156).

- `CostApi::forItems()` lit les éléments demandés en une seule fois : mêmes résultats, moins de requêtes
  (issue #16).

## [0.22.0] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Dépendance aux fournisseurs** (issue #14), dans **Gestion > FinOps > Coûts > Dépendance aux
  fournisseurs** : part de chaque fournisseur dans la dépense des 1, 3, 6 ou 12 derniers mois terminés,
  une table par monnaie. Chaque fournisseur de coûts se relie à la main à un ou plusieurs fournisseurs de
  GLPI. Si GRC Manager est actif, la page montre aussi leur criticité, leurs risques ouverts, les processus
  métier qui en dépendent et le coût de ces processus ; GRC Manager est seulement lu, avec ses propres
  droits. Sans lui, les parts restent complètes et la page le signale.
- **API de lecture des coûts pour les autres plugins** (issue #14) : la classe
  `GlpiPlugin\Finops\CostApi`, versionnée, donne le coût mensuel par fournisseur, par compte, par élément
  de GLPI et par fournisseur de GLPI, dans les droits et les entités de la session. Voir
  `docs/cost-api.md`.

- **Contrats et licences de GLPI à côté des coûts importés** (issue #15), dans **Gestion > FinOps >
  Coûts > Contrats et licences**. Les lignes de coût des contrats et la valeur des licences sont lues
  dans GLPI, jamais modifiées, et réparties par jour sur leur période ; la règle appliquée est affichée
  pour chaque montant. Désactivé par défaut (onglet **Contrats et licences** de la configuration, avec
  la monnaie des montants), et rien n'est compté sans une décision par contrat ou licence : une facture
  déjà importée ou une licence déjà suivie dans la page Microsoft 365 s'écarte du total, et une licence
  liée à un contrat qui porte un coût n'est jamais comptée en plus. Filtres des éléments expirés ou à
  échéance, contrôles de cohérence entre contrats et abonnements, export CSV. Les droits de GLPI sur les
  contrats, les licences et les informations financières s'appliquent ; un mois clos garde ses montants.

- **Coûts de l'IA générative** (issue #171). Nouvelle source en lecture seule : les coûts quotidiens
  d'OpenAI (API Costs) et d'Anthropic (Usage and Cost Analytics API, en bêta) arrivent par projet,
  modèle et clé d'API, dans la monnaie du fournisseur. Rien n'est lu sans un clic sur **Lire
  maintenant** ; aucune requête ni réponse d'IA n'est lue. La clé d'administration est chiffrée par
  GLPI, jamais réaffichée. Relire ne crée pas de doublon et corrige un montant révisé par le
  fournisseur, sauf dans un mois clos. Chaque clé d'API ou projet se rattache à une application de
  GLPI ; budgets, anomalies, prévisions et centres de coût s'appliquent comme pour le cloud. L'écran dit
  ce que le fournisseur ne donne pas (noms, clé de certains coûts).

- **Consommation Scaleway** (issue #27). Nouvelle source en lecture seule par l'API Billing : la
  consommation mensuelle arrive par projet et catégorie de produit, dans la monnaie de Scaleway. Rien
  n'est lu sans un clic sur **Lire maintenant**. La clé d'API n'a besoin que du droit
  `BillingReadOnly` ; sa clé secrète est chiffrée par GLPI, jamais réaffichée, et à ressaisir si
  l'organisation change. Relire ne crée pas de doublon et corrige le mois en cours ; un mois clos ne
  change jamais. Scaleway ne donne ni détail par jour ni remises par projet : l'écran le dit, et ces
  cumuls mensuels sont écartés de la détection d'anomalies.

## [0.21.0] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Coûts Kubernetes par namespace et charge de travail** (issue #131), lus dans
  [OpenCost](https://opencost.io/docs/integrations/api), un outil gratuit installé dans le cluster.
  Réglage dans **Configuration > Sources de coûts**, lecture dans **Gestion > FinOps > Import**.
- **Jamais deux fois le même coût** : par défaut, le coût déjà importé des nœuds est réparti entre les
  namespaces et aucun total ne change. Les coûts d'OpenCost ne s'ajoutent aux totaux que si
  l'administrateur indique que le cluster n'est facturé nulle part ailleurs.
- La **capacité inutilisée** du cluster est affichée à part, et chaque namespace peut être rattaché à
  l'application GLPI du même nom.
- Action automatique **opencostallocation**, une fois par jour, désactivée par défaut.

- **Licences Microsoft 365** (issue #172) : dans **Gestion > FinOps > Optimisation > Licences
  Microsoft 365**, comparez les licences payées à celles qui servent. Pour chaque produit : licences
  achetées, attribuées, disponibles et suspendues, coût mensuel de celles qui ne sont attribuées à
  personne et, si vous l'autorisez, nombre de licences encore attribuées à des comptes désactivés. Le
  prix est saisi ou repris d'un contrat GLPI. L'économie mensuelle est une estimation ; un ticket de
  revue est créé sur clic seulement. Lecture seule par Microsoft Graph : le plugin ne retire jamais
  une licence, n'enregistre aucun nom ni aucune adresse, et n'ajoute rien aux totaux de coûts, pour ne
  pas compter deux fois une facture Microsoft déjà importée.

## [0.20.0] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Étiquettes virtuelles** (issue #168), dans **Gestion > FinOps > Répartition > Étiquettes
  virtuelles** : des règles ordonnées, choisies dans des listes, donnent la valeur d'une étiquette
  (« prod », « PRD » vers « Production ») d'après le fournisseur, le compte, le service, la région, la
  ressource, une étiquette ou l'actif rattaché, avec un aperçu avant l'enregistrement. Elles servent à la
  répartition, à la refacturation, aux budgets, à l'export comptable et à la conformité de l'étiquetage.
  Rien n'est écrit chez le fournisseur ni sur les coûts importés, le total ne change jamais et un mois
  clos garde ses chiffres.
- **Région des coûts** (issue #168) : lue à l'import (colonne `region`, FOCUS, AWS CUR, Azure).

## [0.19.0] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Vues de coûts enregistrées** (issue #169), dans **Gestion > FinOps > Coûts > Vues enregistrées** :
  période relative (mois en cours, mois précédent, 12 derniers mois), filtres, regroupement et export
  CSV. Une vue est personnelle ou partagée avec un groupe.
- **Envoi périodique d'une vue par notification GLPI** (issue #169) : chaque semaine, chaque mois ou à la
  clôture du mois précédent, à des utilisateurs et groupes GLPI. Chaque destinataire ne reçoit que les
  coûts qu'il peut lire, une seule fois par période. Désactivé par défaut : activer l'action automatique
  **costviewreports**.

## [0.18.1] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Changed

- Relevé des forfaits de temps et son export CSV : affichage des tickets aligné sur les droits de GLPI.

- Sources de coûts : le secret enregistré reste lié à son serveur ; le saisir de nouveau quand l'adresse
  de Sangfor SCP, la vérification de son certificat ou la région de l'API OVHcloud change. Les sources
  existantes continuent sans nouvelle saisie.

## [0.18.0] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Coûts du support** (issue #166), Gestion > FinOps > Coûts > Coûts du support : coûts saisis dans
  GLPI sur les tickets, problèmes et changements et temps de leurs tâches, par entité, catégorie,
  groupe, technicien, demandeur ou type, avec tendance mensuelle et export CSV. Le showback de l'onglet
  Répartition peut les ajouter, par entité ou centre de coût.
- **Temps passé par client** (issue #166), même page : relevé mensuel, une ligne par tâche de ticket
  (date, ticket, technicien, durée, catégorie, facturation), valorisé au tarif du technicien ou au
  tarif par défaut. Les tâches couvertes par un forfait de temps sont signalées et non facturées.
  Export CSV, export comptable, clôture qui fige le mois et réouverture, inscrits au journal.
- Configuration, onglet **Support** : tarif horaire par défaut, tarif de chaque technicien et
  catégories de tâches non facturées. Seules les données que vos droits GLPI laissent lire sont
  comptées ; un total partiel est signalé.

### Changed

- Contrôles de sécurité communs de la CI passés en v1.19.0 (parime/glpi-plugin-security#97, #99) ;
  aucun changement pour les utilisateurs.

- Affichage des éléments liés (actifs, tickets, contrats, budgets, personnes) aligné sur les droits de GLPI.

## [0.17.0] - 2026-12-29

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Coûts unitaires** (issue #167), Gestion > FinOps > Coûts > Coûts unitaires : coût par
  utilisateur, poste, ticket résolu ou toute métrique métier, mois par mois, avec tendance.
  Valeurs saisies, importées en CSV ou comptées dans GLPI (utilisateurs actifs, ordinateurs, tickets
  résolus, recherche enregistrée) ; coûts filtrés comme les budgets, une seule devise par métrique.
  Un mois sans valeur, à zéro ou sans coût est « non calculable », avec la raison. Alertes
  facultatives (seuil, hausse) par les notifications GLPI et la tâche « unitcostalerts », encadré sur
  la page des coûts et carte de tableau de bord.

### Security

- **Contrôles de sécurité communs v1.18.1** (parime/glpi-plugin-security#62) : images Docker de la
  CI tirées avec miroir et relances (action `docker-pull`), et seuil du cliquet de couverture
  (`.github/coverage-baseline.txt`, 90,2 %).
- **CI : tests unitaires exécutables sans GLPI** : le job SonarQube Cloud les lance avec
  `tests/bootstrap-unit.php`, qui charge des doublures minimales du cœur GLPI. Ils n'y échouent
  plus, et le cliquet de couverture devient bloquant au lieu d'indicatif.

## [0.16.0] - 2026-12-28

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Recommandations d'économies des fournisseurs** (issue #132). Nouvelle page **Gestion > FinOps >
  Optimisation > Recommandations des fournisseurs**, ouverte depuis la page d'optimisation et la
  carte du tableau de bord : recommandations de la catégorie Coût d'**Azure Advisor** et d'**AWS
  Cost Optimization Hub** (redimensionnement, ressources inactives, réservations, Savings Plans),
  lues en lecture seule avec les mêmes identifiants que les lectures de coûts (#3, #4). Il suffit de
  cocher **Lire aussi les recommandations d'économies** sur un compte AWS ou un abonnement Azure
  (Configuration > Plugins > FinOps, onglet Sources de coûts) ; bouton **Lire les recommandations**
  sur la page, ou tâche planifiée quotidienne `providerrecommendations`, désactivée à
  l'installation. Chaque recommandation est rattachée à la ressource FinOps de même identifiant
  (et donc à l'actif GLPI lié), avec l'économie mensuelle estimée dans sa devise (jamais
  additionnée entre devises), l'effort ou l'impact et le statut chez le fournisseur. Suivi dans
  GLPI : **À étudier**, **Retenue**, **Écartée** (motif obligatoire) ; une recommandation retenue
  que le fournisseur ne propose plus devient **Réalisée**. Ticket prérempli proposé, créé seulement
  sur clic. Nouvelle carte de tableau de bord « économies identifiées et réalisées ». Rien n'est
  jamais appliqué, reporté ni écarté chez le fournisseur. Tests sur de faux serveurs bâtis d'après
  la documentation officielle d'AWS et de Microsoft.

## [0.15.0] - 2026-12-28

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Security

- **Contrôles de sécurité communs v1.16.1** (PR #161, depuis v1.15.6) : règle Semgrep bloquante
  contre un secret déchiffré par `GLPIKey::decrypt()` écrit dans un fichier ou un journal, essai
  CSRF de la matrice d'accès commune valable sous GLPI 12 (en-têtes `Origin` et `Sec-Fetch-Site`
  d'un autre site), téléchargement d'axe-core fiable pour le parcours des pages (registre npm,
  jsDelivr puis unpkg, empreinte vérifiée).

- **Contrôles de sécurité communs v1.17.0** (depuis v1.16.1, parime/glpi-plugin-security#62) :
  cliquet de couverture des tests (la couverture globale, tests unitaires et d'intégration, ne peut
  plus passer de plus de 0,5 point sous le seuil `.github/coverage-baseline.txt`, qui ne fait que
  monter), OpenSSF Scorecard (`.github/workflows/scorecard.yml`), rapport qualité joint à chaque
  version publiée (couverture, notes SonarQube Cloud, PHPStan, tests, Scorecard, contrôles du
  commit), badges OpenSSF Scorecard et niveau PHPStan dans les README.

## [0.14.0] - 2026-12-27

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Sauvegarde des données du plugin avant la désinstallation et avant chaque mise à jour, avec
  restauration** (issue #127). Composant commun du modèle de plugin
  (parime/glpi-plugin-template#41, version de #46), repris tel quel : export complet sous
  `files/_plugins/finops/backups/` avant la désinstallation (arrêtée avant toute suppression si
  l'export échoue, actions automatiques remises), copie `pre-update-<version>` avant chaque
  migration (jamais écrasée après un échec ; mise à jour non lancée si la copie échoue), version des
  données dans chaque fichier (la copie d'avant mise à jour porte la version des données et la
  version cible), commandes console `plugins:finops:backup:list`, `create`, `restore` et
  `rollback`, simulées sans `--apply`. Fichiers signés avec la clé de GLPI, hors de la racine web,
  jamais servis par une page ; clés AWS, secret Azure, clés OVHcloud et identifiants Sangfor copiés
  chiffrés. Procédure SQL documentée pour lancer le retour arrière quand le plugin ne s'active plus
  (nouvelle étape du tutoriel).

- **Assistant de première configuration** (issue #128), repris du composant commun du modèle de
  plugin. Nouvel onglet **Assistant de configuration** dans Configuration > Plugins > FinOps : une
  étape par réglage, avec son état calculé à chaque affichage (badge **Fait** vert, **À faire**
  orange, **Facultatif** gris, **Passée**), une explication, le chemin complet du menu et un bouton
  **Ouvrir le réglage** : source de coûts (compte AWS, Azure, OVHcloud, Sangfor ou fichier CSV
  importé), devise par défaut, premier budget, règles de refacturation, forfaits de temps
  (facultatif), actions automatiques (alertes de budget et anomalies activées et déjà lancées par le
  cron, lectures planifiées d'AWS et d'Azure activées dès qu'un compte les demande) et droits des
  profils. À la première visite de la page de configuration dans la session, l'assistant s'affiche
  tant qu'une étape reste à faire ; « Passer l'assistant » et « Terminer » l'empêchent de revenir
  seul, un encadré de l'onglet Général y ramène. L'assistant ne modifie aucun réglage : il ne garde
  que son propre état, retiré à la désinstallation.

- **Forfaits de temps** (issue #138). Une période de crédit (dates, heures ou jours achetés,
  demi-journées possibles, report du reliquat) se pose sur un contrat GLPI, depuis son nouvel onglet
  **Forfaits de temps**. Le décompte lit la durée des tâches des tickets liés au contrat (liaison
  native contrat et ticket), datées dans la période : rien n'est recopié, modifier une tâche modifie
  le solde. Arrondi réglable par tâche (5 à 60 minutes), tâche marquable « non décomptée » avec un
  motif (garantie, geste commercial), taux horaire facultatif pour valoriser la consommation et le
  dépassement. Seuils d'alerte réglables (80 % et 100 % par défaut), tâche automatique
  `timecreditalerts` et notification GLPI facultative (cibles administrateur et responsable du
  forfait). Le ticket lié reçoit un onglet avec le solde, le temps décompté sur ce ticket et un
  avertissement quand le forfait s'épuise. Page **Gestion > FinOps > Budgets > Forfaits de temps** :
  forfaits à surveiller ou en dépassement, relevé mensuel des tâches et export CSV.

### Changed

- Droits de gestion (budgets, règles de refacturation) et création des notifications (budgets,
  anomalies) mis en commun, sans changement visible.

### Fixed

- **Commentaires CSRF** (PR #157). Les pages ne citent plus le hook `csrf_compliant`, que GLPI
  ignore depuis la version 11.0, et le hook est retiré de `setup.php`. Le contrôle CSRF reste fait
  par le cœur sur chaque envoi : jeton sous GLPI 11, en-têtes `Origin` et `Sec-Fetch-Site` sous
  GLPI 12. Aucun changement de comportement.

## [0.13.0] - 2026-12-27

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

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

### Documentation

- **Captures d'écran pour le catalogue des plugins GLPI** (`docs/screenshots/`, déclarées dans
  `finops.xml`), prises sur la version publiée avec des données fictives (société « Démo SA ») :
  coûts par fournisseur et par mois, ressources rattachées aux actifs avec l'étiquetage
  obligatoire, coût d'un serveur, répartition par entité, budgets, anomalies, prévisions, showback
  par centre de coût. Les URL visent main : le catalogue les affiche après la publication.

## [0.12.0] - 2026-12-25

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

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

### Changed

- **CI : contrôles de sécurité communs v1.15.5** (parime/glpi-plugin-security#80). Le badge Weblate
  sort du jeu commun de badges du README et donne un avertissement s'il revient.

- **CI : une PR de documentation seule ne lance plus les jobs lourds** (glpi-plugin-security
  v1.15.6). README et autres `.md` de la racine, `.md` et captures de `docs/`, fragments de
  CHANGELOG, formulaires d'issue et fiche du catalogue (`finops.xml`) : installations dans un vrai
  GLPI, PHPUnit, parcours des pages, mise à jour et tests d'intégration sont sautés (« skipped »,
  accepté pour un contrôle exigé). Tout autre fichier, même inconnu, lance tout ; push, nuit et
  lancement manuel aussi. Les contrôles légers (fragments, fiche du catalogue par xmllint, charte,
  archive, secrets, CodeQL) et l'analyse SonarQube Cloud tournent toujours. « Quality Gate »
  échoue désormais si un job attendu échoue ou est annulé : avant, il était sauté, ce que GitHub
  compte comme réussi.

### Fixed

- **Boutons qui se chevauchaient** (issue #137) : sur l'onglet Budgets, « + Nouveau budget »
  passait sous « Vérifier maintenant » (1440 px), et « Vérifier maintenant » sortait de l'écran à
  1024 px. Les deux boutons passent à la ligne au lieu de se comprimer, et descendent sous les
  chiffres clés quand la place manque. Même défaut corrigé sur l'onglet Répartition (« Afficher » et
  « Exporter en CSV » tronqués à 1024 px). Les autres groupes de boutons (en-têtes de cartes des
  onglets Budgets, Répartition, Anomalies, Import, Ressources et Sangfor) peuvent aussi passer à la
  ligne. Classes Bootstrap de GLPI, sans CSS propre au plugin.

### Documentation

- **Captures d'écran pour le catalogue des plugins GLPI** (`docs/screenshots/`), prises sur la version publiée avec des données fictives (société « Démo SA ») :
  coûts par fournisseur et par mois, ressources rattachées aux actifs avec l'étiquetage
  obligatoire, coût d'un serveur, répartition par entité, budgets, anomalies, prévisions, showback
  par centre de coût.

- **Présentation du plugin revue** (issue #133, catalogue des plugins GLPI et README) : la
  description ne parlait que de l'import CSV et présentait comme à venir ce qui est livré. Elle cite
  désormais les imports AWS CUR, Azure et FOCUS, les connexions OVHcloud et Sangfor SCP, les
  budgets, anomalies, prévisions, showback et chargeback, l'export comptable, les ressources
  sous-utilisées et l'étiquetage obligatoire. Listes Markdown lisibles par le catalogue, 7 langues
  (et non 18, qui était le nombre de fichiers de traduction), 15 mots-clés par langue alignés FR/EN.

- **Fiche du catalogue : section « Avec nos autres plugins »** (PR #139, `finops.xml`) : une ligne
  par plugin de la famille (Configuration GLPI Auto, Inventaire Docker, AssetSign, GRC Manager) dit
  à quoi il sert en complément ; FinOps n'a pas d'intégration de code avec eux, aucune n'est
  annoncée. La phrase « Logiciel libre (GPL), auto-hébergé. Interface en 7 langues. » est retirée :
  elle n'apprenait rien.

## [0.11.1] - 2026-12-23

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Changed

- **CI : contrôles de sécurité communs v1.15.4** (parime/glpi-plugin-security#78). Le contrôle de
  l'archive publiée refuse aussi les consignes destinées aux assistants de code (`AGENTS.md`,
  `CLAUDE.md`, `.cursorrules`).

### Fixed

- **Archive publiée sans consignes des assistants de code** : `AGENTS.md`, destiné aux assistants
  de code qui travaillent sur le dépôt, est un fichier de développement ; il est exclu de l'archive
  (`export-ignore`). Aucun changement du plugin.

## [0.11.0] - 2026-12-23

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Prévisions et tendances des coûts** (issue #17). Nouvel écran **Prévisions et tendances**,
  ouvert depuis **Gestion > FinOps > Coûts**, une section par devise (jamais d'addition entre
  devises), sur les coûts des entités de la session :
  - projection de la fin du mois en cours : coût consommé plus la moyenne quotidienne multipliée
    par les jours restants, avec une fourchette (1,96 écart type des coûts quotidiens multiplié par
    la racine des jours restants), jamais sous le coût déjà consommé ;
  - prévision des trois mois suivants par régression linéaire sur les 12 derniers mois complets (au
    moins 3), avec l'intervalle de prévision à 95 % qui s'élargit avec l'horizon, jamais négative ;
  - tendance de chaque fournisseur et de chaque service sur les 6 derniers mois complets, en % du
    coût mensuel moyen (en hausse, en baisse ou stable sous 5 %).

  La méthode est expliquée sur la page. Le tableau de bord de GLPI gagne deux cartes : **FinOps :
  coût projeté en fin de mois** (avec la fourchette) et **FinOps : coûts des derniers mois et
  prévision** (barres), dans la devise principale.

### Changed

- **CI : contrôles de sécurité communs v1.15.3** (parime/glpi-plugin-security#74, #76). L'archive
  publiée est contrôlée aussi pour les documents et scripts internes (`composer.lock` de dev,
  `CHARTE.md`, `tools/`, brouillons sous `docs/`), et un contrôle dans un vrai GLPI vérifie que tout
  secret chiffré par GLPIKey est déclaré à GLPI.

### Security

- **Comptes OVHcloud et Sangfor : secrets repris au changement de clé de GLPI** (PR #122). Les clés
  OVHcloud et l'identifiant et le mot de passe Sangfor sont chiffrés par la clé de GLPI ; leurs
  colonnes sont désormais déclarées à GLPI, si bien que la commande de changement de clé
  (`glpi:security:change_key`) les rechiffre comme les autres secrets. Sans cela, les lectures
  échouaient après un changement de clé. Si la clé de GLPI a déjà été changée depuis
  l'enregistrement d'un compte, saisissez à nouveau ses secrets.

## [0.10.0] - 2026-12-21

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Anomalies de coût** (issue #18). Nouvel écran **Gestion > FinOps > Anomalies** qui signale les
  hausses brutales de coût, par fournisseur et par service, avec une méthode simple et expliquée à
  l'écran :
  - coût quotidien habituel : médiane des jours précédents sur une fenêtre réglable (28 jours par
    défaut), un jour sans coût comptant pour zéro ;
  - écart habituel : écart absolu médian (MAD) multiplié par 1,4826, au moins un dixième du coût
    habituel ;
  - anomalie quand le coût du jour dépasse le coût habituel d'au moins 3 écarts habituels (réglable)
    et d'au moins 10 (montant minimal réglable, dans la devise des coûts) ; gravité « forte » à partir
    du double du seuil.

  Chaque entité, fournisseur, service et devise forme une série distincte : des montants en devises
  différentes ne sont jamais additionnés. Une action automatique quotidienne recalcule les 31
  derniers jours dans toutes les entités ; le bouton **Détecter maintenant** (droit de modification
  de FinOps) le fait pour les entités de la session, qui sont aussi les seules affichées. Les seuils
  se règlent dans la page de configuration du plugin, qui propose aussi une **notification GLPI**
  facultative (« FinOps - Cost anomaly », désactivée par défaut, au plus 20 envois par détection). Le
  tableau de bord de GLPI gagne la carte **FinOps : anomalies de coût des 30 derniers jours**.

- **Cartes FinOps du tableau de bord de GLPI** (issue #23). Le catalogue des cartes du tableau de
  bord natif (Accueil > Tableau de bord, mode édition) propose un groupe **FinOps** :
  - coût du dernier mois importé ;
  - évolution sur le mois précédent, en pourcentage ;
  - principaux fournisseurs et principaux services du mois (nombres, barres ou camembert) ;
  - ressources non rattachées à un actif ;
  - budgets dépassés, menacés ou dans le budget ;
  - sources de coûts (comptes OVHcloud et Sangfor) dont la dernière lecture a échoué.

  Les cartes ne sont proposées et calculées qu'avec le droit de lecture de FinOps : sur un tableau
  de bord partagé, un profil sans ce droit ne voit pas la carte et n'en reçoit aucune donnée. Tous
  les chiffres sont limités aux entités de la session. Les montants portent sur la devise
  principale du mois, jamais additionnée à une autre devise. Chaque carte mène à l'écran FinOps
  correspondant ; le lien vers les sources n'est donné qu'à qui peut les régler.

### Changed

- **Tests** (#114) : nouveaux tests d'intégration du cycle de vie du plugin (mise à jour rejouée sans
  doublon, migration depuis une version sans étiquettes de ressource, désinstallation complète puis
  réinstallation) et de l'import d'une ressource déjà connue (première et dernière date, étiquettes
  de la ligne la plus récente), plus un message propre à chaque erreur du lecteur de fichiers.

## [0.9.0] - 2026-12-21

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Import des exports au format FOCUS** (issue #105). Un fichier de coûts au format FOCUS
  (FinOps Open Cost and Usage Specification 1.0 ou plus récente, produit par AWS, Azure, Google
  Cloud, Oracle...) se dépose dans **Gestion > FinOps > Import** comme un CSV : il est reconnu à
  ses colonnes obligatoires et l'aperçu affiche le badge « Format FOCUS ». Correspondance d'après
  la spécification officielle (https://focus.finops.org/focus-specification/) : date
  `ChargePeriodStart`, fournisseur `ServiceProviderName` ou `ProviderName`, compte `SubAccountId`
  ou `BillingAccountId`, service `ServiceName`, ressource `ResourceId` ou `ResourceName`, coût
  `BilledCost` (coût facturé, jamais additionné à `EffectiveCost`), devise `BillingCurrency`,
  étiquettes `Tags`. Toutes les catégories de charge sont gardées avec leur signe, pour que le
  total corresponde aux factures. Le format apparaît aussi dans **Configuration > Sources de
  coûts**. Le CSV commun ne change pas.

- **Import des rapports AWS Cost and Usage Report (CUR) en CSV** (issue #3). Un export CUR,
  historique (en-têtes `lineItem/UsageStartDate`...) ou CUR 2.0 d'AWS Data Exports (en-têtes
  `line_item_usage_start_date`...), se dépose dans **Gestion > FinOps > Import**, tel quel ou
  compressé en gzip (`.csv.gz`, forme de livraison d'AWS) : il est reconnu à ses colonnes et
  l'aperçu affiche le badge « Format AWS CUR ». Correspondance d'après la documentation d'AWS
  (https://docs.aws.amazon.com/cur/latest/userguide/data-dictionary.html et
  https://docs.aws.amazon.com/cur/latest/userguide/table-dictionary-cur2.html) : date
  `UsageStartDate`, fournisseur `aws`, compte `UsageAccountId`, service `product/ProductName` ou
  le code produit, ressource `ResourceId`, coût non mixé `UnblendedCost`, devise `CurrencyCode`,
  étiquettes `resourceTags/user:*` (sans le préfixe `user:`) et `resourceTags/aws:*` du CUR
  historique. Tous les types de ligne sont gardés avec leur signe (les lignes `SavingsPlanNegation`
  compensent l'usage couvert par un Savings Plan), pour que le total corresponde à la facture. La
  décompression est bornée par la taille maximale d'import. Le format apparaît aussi dans
  **Configuration > Sources de coûts**. L'export FOCUS d'AWS reste lu par l'import FOCUS ; l'API
  Cost Explorer viendra plus tard.

- **Import des exports Azure Cost Management en CSV** (issue #4). Un export « Cost and usage
  details » d'Azure, coût réel (« actual ») ou coût amorti (« amortized »), Enterprise Agreement
  ou Microsoft Customer Agreement, se dépose dans **Gestion > FinOps > Import**, tel quel ou
  compressé en gzip : il est reconnu à ses colonnes (noms comparés sans tenir compte de la casse ni
  des espaces, comme l'annonce la documentation) et l'aperçu affiche le badge « Export Azure, coût
  réel » ou « coût amorti » quand le fichier permet de le dire (achats d'engagements ou heures
  inutilisées). Correspondance d'après la documentation de Microsoft
  (https://learn.microsoft.com/en-us/azure/cost-management-billing/automate/understand-usage-details-fields) :
  date `Date` (`BillingPeriodStartDate` pour les lignes d'arrondi), fournisseur `Provider` ou
  `azure`, compte `SubscriptionId`, service `MeterCategory` puis `ProductName`, ressource
  `ResourceId`, coût `CostInBillingCurrency`, devise `BillingCurrencyCode` ou `BillingCurrency`,
  étiquettes `Tags` (objet JSON). Les dates JJ/MM/AAAA ou MM/JJ/AAAA sont lues dans l'ordre déduit
  du fichier ; une date indécidable rejette la ligne plutôt que de la mal dater. Il ne faut pas
  importer l'export réel et l'export amorti d'une même période. L'export FOCUS d'Azure reste lu
  par l'import FOCUS ; l'API viendra plus tard.

## [0.8.1] - 2026-12-16

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Fixed

- Archive publiée sans documents internes : la copie de la charte commune (`CHARTE.md`, dont la
  référence est dans glpi-plugin-template) et le brouillon d'annonce du forum
  (`docs/forum-announcement.md`) sont exclus de l'archive (`export-ignore`). Aucun changement du
  plugin.

## [0.8.0] - 2026-12-16

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Export comptable** (issue #22) : Gestion > FinOps > Répartition, encadré « Export comptable ».
  Les coûts d'un mois, par entité et centre de coût (étiquette `cost-center`, réglable), une ligne
  par entité, centre de coût et devise (mois, entité, identifiant de l'entité, centre de coût,
  montant à deux décimales, devise, nombre de lignes de coût), dans un fichier CSV que la
  comptabilité importe sans retraitement. Seules les entités actives de la session sont exportées.
  Les cellules de texte qui commencent par `=`, `+`, `-`, `@`, une tabulation, un retour chariot ou
  un saut de ligne sont préfixées d'une apostrophe (injection de formules) ; les montants négatifs
  restent des nombres.
- **Journal des exports** : qui, quand, quel mois, depuis quelle entité (et ses entités filles),
  nombre de lignes, totaux par devise et format du fichier ; les réouvertures de mois y figurent
  aussi.
- **Mois clos figé** : un export peut clore le mois dans les entités exportées. L'import (fichier
  CSV, OVHcloud, Sangfor SCP) n'y ajoute alors plus aucune ligne (lignes comptées à part dans
  l'aperçu et dans le message de fin d'import) et un import qui contient des coûts de ce mois ne se
  supprime plus. Liste des mois clos sur la page Répartition ; rouvrir un mois demande le droit de
  purge et ne concerne que les entités de la session.
- Configuration > Plugins > FinOps, onglet Général : **séparateur de colonnes** (point-virgule,
  virgule, tabulation, barre verticale), **séparateur décimal** (virgule ou point) et **encodage**
  (UTF-8 avec marque d'ordre des octets, UTF-8, Windows-1252, ISO-8859-15) de l'export comptable.

### Changed

- **CI : couverture des tests d'intégration dans SonarQube Cloud** (parime/glpi-plugin-security#62) :
  la suite PHPUnit complète, lancée dans un vrai GLPI 12, est mesurée avec pcov et son rapport est
  transmis à SonarQube Cloud avec celui des tests unitaires. L'analyse devient un job de la CI
  (`ci.yml`), le workflow `sonar.yml` séparé est supprimé.

- **CI : analyse SonarQube Cloud** (parime/glpi-plugin-security#62) : fiabilité, sécurité,
  maintenabilité et couverture des tests unitaires, réglages dans `sonar-project.properties`,
  badges qualité dans les README.

- **Tests** (parime/glpi-plugin-security#62) : nouveaux tests d'intégration du menu et de l'onglet des
  profils selon le droit FinOps, du fichier déposé en attente d'import (jeton, expiration,
  suppression), du journal des imports limité aux entités de la session et des messages d'échec
  des fournisseurs, qui ne reprennent jamais le détail technique.

- **CI** (PR #90) : les mises à jour de dépendances de développement proposées par Dependabot
  n'exigent plus d'entrée de CHANGELOG.

- **CI : couverture mesurée aussi sur GLPI 11** (suite de #93) : le job GLPI 12 devient une matrice
  GLPI 11 et 12 (le nom du contrôle requis GLPI 12 ne change pas ; matrice d'accès, test XSS et
  PHPStan GLPI 12 restent sur GLPI 12). SonarQube Cloud fusionne les deux rapports de couverture,
  ce qui mesure les branches propres à GLPI 11 : liste `GLPI_SERVERSIDE_URL_ALLOWLIST` de
  `Compat\Http` et refus des transports OVHcloud et Sangfor SCP avant tout appel.
- **Tests** : la copie d'adresse soumise à la liste (sans port ni identifiants) est vérifiée sur
  GLPI 11 et 12 ; sur GLPI 12, aucune adresse n'est refusée à ce niveau ; le refus affiche le même
  message explicite pour OVHcloud et Sangfor SCP.

- CI : paquets installés même quand un dépôt tiers du runner GitHub (packages.microsoft.com, 403
  sur Ubuntu 26.04) fait échouer `apt-get update` ; contrôles communs passés à v1.15.1.

### Security

- Export comptable : droit de modification du plugin (l'export écrit au journal et peut clore le
  mois), vérifié côté serveur ; requête POST avec jeton CSRF ; réouverture d'un mois : droit de
  purge. Coûts, journal et mois clos limités aux entités de la session. Matrice d'accès et test XSS
  de bout en bout complétés (`tests/security/*.d/22-accounting-export.*`).

- **Contrôles de sécurité communs v1.15.0** : règles Semgrep sur les exports CSV (formules neutralisées) et sur la liste d'adresses autorisées de GLPI pour les appels HTTP sortants ; analyse SonarQube Cloud par le même workflow commun ; `sonar-project.properties` exclu de l'archive publiée.

- **Alertes de sécurité SonarQube Cloud** (issue #85) : les quatre alertes encore ouvertes sont des
  faux positifs, justifiés dans le code. Signature SHA1 et remplissage RSA PKCS#1 v1.5 imposés par
  les API OVHcloud et Sangfor SCP ; schéma `http://` de l'adresse du proxy de GLPI, comme dans le
  cœur GLPI (le trafic HTTPS passe dans un tunnel CONNECT, chiffré de bout en bout). L'adresse du
  proxy, jusqu'ici construite deux fois, est calculée à un seul endroit et testée.

- **Exports CSV** (export comptable, relevés de showback et de chargeback) : une seule fonction de
  neutralisation, `AccountingCsv::neutralizeRow()`, appliquée à chaque ligne écrite, en-têtes
  compris ; la copie `AllocationMath::csvCell()` est retirée. Toute cellule qui commence par `=`,
  `+`, `-`, `@`, une tabulation, un retour chariot ou un saut de ligne (et leurs formes pleine
  chasse) est préfixée d'une apostrophe ; les nombres, montants négatifs compris, restent des
  nombres.
- **Appels sortants** (OVHcloud, Sangfor SCP, vérification de la dernière version) : respecte la
  liste `GLPI_SERVERSIDE_URL_ALLOWLIST` de GLPI 11 (protocole et hôte ; le port n'est pas contrôlé,
  pour ne pas couper les connecteurs existants), celle des webhooks, flux RSS et calendriers
  externes du cœur. Une adresse refusée n'est jamais appelée, avant toute résolution DNS, avec un
  message explicite. Les redirections restent refusées. GLPI 12 n'a plus cette liste (contextes de
  réseaux privés du client HTTP du cœur, inchangés).

- **Contrôles de sécurité communs v1.15.2** (parime/glpi-plugin-security#71) : la règle Semgrep
  sur la liste d'adresses autorisées ne signale plus `Toolbox::callCurl()` appelé avec
  `check_url_safeness` à `true`, déjà contrôlé par GLPI lui-même.

## [0.7.0] - 2026-12-05

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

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
- Pour chaque constat : coût mensuel (dernier mois connu), **économie estimée** (tout le coût,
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

## [0.6.0] - 2026-12-05

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Showback et chargeback** (issue #7) : Gestion > FinOps > Répartition. Le showback répartit les
  coûts importés d'une période de mois choisie par entité GLPI, centre de coût (étiquette
  `cost-center`, réglable), étiquette au choix (`app`, `team`...), service, fournisseur ou compte,
  avec la part de chacun et une ligne **Non affecté** toujours visible (coûts qui ne portent pas la
  valeur). Un relevé par devise, jamais d'addition entre devises ; export CSV (formules neutralisées).
- Règles de refacturation (chargeback) : destinataires (mêmes axes), coûts partagés (les coûts non
  affectés, plus en option ceux d'un fournisseur, compte, service, centre de coût ou d'une étiquette
  `clé=valeur`, comme les portées des budgets) et clé de répartition : directe (les coûts partagés
  restent non affectés), au prorata des coûts directs, à parts égales ou clé manuelle en
  pourcentages (le reste sous 100 % reste visible comme non affecté). Relevé par destinataire (coûts
  directs, part des coûts partagés, total) et export CSV. Aucune écriture comptable ni aucun montant
  écrit dans GLPI. Droits : lecture et export avec le droit de lecture du plugin, création et
  modification des règles avec le droit de modification, suppression avec le droit de purge ;
  coûts et règles limités aux entités de la session (règles récursives comprises).
- Configuration > Plugins > FinOps, onglet Général : **Clé de répartition par défaut** proposée à
  la création d'une règle.

## [0.5.0] - 2026-12-04

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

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

## [0.4.0] - 2026-11-30

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Budgets et alertes de surcoût** (issue #9) : Gestion > FinOps > Budgets. Un budget donne un
  montant par mois, trimestre ou année pour une portée : toute une entité (avec ou sans ses entités
  filles), un fournisseur, un compte, un centre de coût (étiquette `cost-center`, réglable) ou une
  étiquette `clé=valeur`. La page compare chaque budget aux coûts importés de la période en cours
  (même devise seulement) : consommé, reste, projection de fin de période au rythme courant, statut
  (dans les clous, en risque, seuil d'alerte atteint, dépassé), filtres « dépassés » et « en risque ».
- Alertes : seuil d'alerte (80 % par défaut), dépassement (100 %) et projection au-dessus du budget,
  notées une seule fois par budget et par période (historique visible sur la fiche du budget) et
  envoyées par les notifications GLPI (modèle « FinOps - Budget alert », trois événements, cibles
  « Administrateur » et « Responsable du budget », réglables dans Configuration > Notifications).
  Tâche automatique quotidienne « budgetalerts » et bouton « Vérifier maintenant ».
- Lien facultatif avec un budget natif de GLPI (Gestion > Budgets) : l'enveloppe reste dans GLPI, le
  budget FinOps en suit la consommation cloud ; le budget natif reçoit un onglet FinOps.
- Page d'accueil (Coûts) : cartes « Budgets dépassés », « Budgets en risque » et « Budgets actifs ».

### Changed

- Configuration > Plugins > FinOps, onglet Général : seuils d'alerte et de dépassement proposés à la
  création d'un budget, étiquette du centre de coût.
- Droits du plugin : « Rattacher des ressources aux actifs » devient « Rattacher des ressources aux
  actifs, gérer les budgets » ; « Supprimer un import » devient « Supprimer un import ou un budget ».

## [0.3.0] - 2026-11-28

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Rattachement assisté des ressources aux actifs de GLPI** (issue #6) : pour chaque ressource pas
  encore rattachée, la page Gestion > FinOps > Ressources propose un ordinateur, une application ou
  un matériel réseau, avec la règle qui l'a trouvé. Règles, dans l'ordre réglé dans Configuration >
  Plugins > FinOps, onglet Général (« Règles de correspondance des actifs ») : identifiant d'instance
  égal à l'UUID de l'actif, UUID d'une machine virtuelle de l'inventaire (l'hôte est proposé), numéro
  de série, nom (identifiant ou étiquette `name`), étiquette `glpi_id` (`12` ou `Computer:12`).
- Une règle qui trouve plusieurs actifs ne propose rien (« Plusieurs actifs correspondent ») et laisse
  la main à la suivante. Rien ne se rattache tout seul : on coche les propositions justes puis on
  confirme, en masse ou depuis la fiche de la ressource ; chaque proposition est recalculée et
  vérifiée (entité de la ressource, droit de lire l'actif) au moment de la confirmation.

### Fixed

- **Ajout d'une plateforme Sangfor SCP derrière un pare-feu applicatif** (issue #48) : le formulaire
  envoyait l'adresse complète (`https://10.0.0.1:4430`) dans un champ `url`, motif qu'un pare-feu
  applicatif (par exemple FortiWeb, signature « RFI Injection ») peut prendre pour une inclusion de
  fichier distant et bloquer. Le nom (ou l'adresse IP) et le port se saisissent désormais dans deux
  champs séparés, `https://` est affiché devant et imposé par le serveur : aucune URL ne part dans la
  requête. Les plateformes déjà enregistrées ne changent pas ; les contrôles de l'adresse restent les
  mêmes (https seulement, sans chemin, paramètre ni identifiant).
- **OVHcloud : coûts de consommation Public Cloud perdus** (issue #41) : dans
  `/cloud/project/{id}/usage/history/{usageId}`, les prix de `resourcesUsage` sont portés par
  `resources[].components[]`, qui n'était pas parcouru (lignes rejetées, coûts manquants), et
  `hourlyUsage.quantum` est un objet (`notebook`, `processingUnit`) qui était écarté. Les deux sont
  désormais lus, d'après le modèle officiel `cloud.usage.UsageHistoryDetail` ; un composant donne une
  ligne par composant (libellé « type nom », ressource `resourceId`).
- **Connexion à Sangfor SCP : lecture de la clé publique** (issue #42) : la réponse de
  `/janus/v2/public-key` et de `/janus/public-key` est acceptée sous ses deux formes documentées,
  sans enveloppe (`{"public_key": "..."}`, exemples de la documentation OPEN-API 6.10.0) ou dans
  l'enveloppe commune `{code, message, data}`. L'ancienne adresse (SCP 6.3.0 à 6.7) est désormais
  essayée dès que la v2 ne donne pas de clé utilisable (code 400, 404 ou 5xx, réponse sans clé), et
  plus seulement sur 404 ; elle ne l'est pas sur 401, 403 ou 429, les deux adresses partageant la
  même limite d'appels.

## [0.2.0] - 2026-11-27

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Étiquetage obligatoire et ressources sans propriétaire** (issue #19) : réglage des étiquettes
  attendues (par défaut `owner`, `cost-center`, `env`) et de l'étiquette du propriétaire dans
  Configuration > Plugins > FinOps, onglet Général. La page Gestion > FinOps > Ressources affiche le
  taux de conformité global, par fournisseur et par compte, les étiquettes manquantes de chaque
  ressource et un filtre « Étiquetage à corriger seulement ».
- Le propriétaire est rapproché d'un utilisateur de GLPI par son identifiant de connexion ou son
  adresse de courriel (casse ignorée) : vert s'il est retrouvé, orange s'il est inconnu, rouge si
  l'étiquette manque. Rien n'est modifié chez le fournisseur ni dans GLPI.
- Chaque ressource garde les étiquettes de sa ligne de coût la plus récente ; la mise à jour les
  reprend une fois des coûts déjà importés.

- **Version du plugin** (issue #38, composant commun parime/glpi-plugin-template#12). En tête de
  l'onglet Général de la configuration : version installée, dernière version publiée sur GitHub et
  badge « À jour », « Mise à jour disponible » (avec les notes de version et l'archive) ou
  « Dernière version inconnue » avec la raison. Délai de 3 s, résultat gardé 12 h, dernier résultat
  réussi réutilisé si GitHub ne répond pas, proxy de GLPI ; réglage « Vérifier les nouvelles
  versions sur GitHub » pour un serveur sans accès à Internet.

### Changed

- Contrôles de sécurité communs v1.11.3 (écart `config-version-premier` : l'encadré « Version du
  plugin » en premier bloc de la configuration, parime/glpi-plugin-template#18).

- **Configuration** : l'encadré « Version du plugin » est le premier bloc de l'onglet Général,
  au-dessus de la carte des réglages (charte du modèle, section 9 bis, issue 18 du modèle :
  parime/glpi-plugin-template#18).

- CI : contrôles de sécurité communs glpi-plugin-security v1.10.2, qui rétablit le contrôle
  d'ergonomie (réglages, menus, en-têtes), en avertissement le temps de l'issue de navigation #37.

- **Navigation** (issue #37) : la page de configuration (Configuration > Plugins > FinOps) ne
  contient plus de lien vers les écrans du quotidien ; l'onglet À propos indique le menu
  Gestion > FinOps (coûts, ressources, import) par une phrase.
- Les liens de GLPI vers une ressource, une ligne de coût ou un import (historique, recherche)
  ouvrent les pages Ressources, Coûts ou Import du plugin, et non plus le formulaire générique de
  GLPI, vide pour ces objets.
- Badges aux couleurs de thème (`bg-*-subtle text-*-emphasis`), lisibles au contraste WCAG AA ;
  le bouton « Ouvrir » de l'actif rattaché à une ressource se distingue sans la couleur.
- CI : contrôle d'ergonomie et parcours de toutes les pages de nouveau bloquants.

- CI : contrôles de sécurité communs glpi-plugin-security v1.10.1 (secrets, dépendances, CodeQL,
  test de mise à jour depuis la version publiée, tests d'intégration en français, parcours de toutes
  les pages en avertissement le temps de l'issue de navigation #37).

- CI : contrôles de sécurité communs glpi-plugin-security v1.11.1 (encadré « Version du plugin »
  exigé sur la page de configuration). Une PR qui ne touche que la documentation saute les
  contrôles qui démarrent un vrai GLPI (`heavy-paths`) ; un nouveau commit sur une PR annule
  l'exécution précédente de la CI et des contrôles communs, jamais sur un push de main ou dev.

- **Contrôles de sécurité communs v1.12.2** : éléments du cœur de GLPI reconnus par le parcours des pages.

- **Contrôles de sécurité communs v1.12.1** : parcours des pages en tranches parallèles (CI plus
  rapide).

## [0.1.0] - 2026-11-21

- Publiée dans le catalogue de la marketplace GLPI (`finops.xml`).

### Added

- **Socle du plugin FinOps** (issue #1), créé depuis le modèle commun : clé `finops`, espace de noms
  `GlpiPlugin\Finops`, GLPI 11 et 12 (couche `src/Compat/`), une seule entrée de menu (Gestion >
  FinOps) avec sa page d'accueil, page de configuration en onglets (Général : devise par défaut et
  taille maximale d'un fichier ; Sources de coûts ; À propos), droit du plugin attribuable depuis
  l'onglet FinOps des profils, 18 langues.
- Sources de coûts extensibles : une source est une classe `src/Source/<Nom>Source.php`, découverte
  sans liste centrale ; tables découvertes par l'installeur (`src/Install/*Tables.php`).
- CI : CI officielle GLPI, installation, PHPUnit et PHPStan sur GLPI 12, chargement des classes sur
  PHP 8.2 à 8.5, matrice d'accès et test XSS de bout en bout en fragments (`tests/security/*.d/`),
  traductions complètes, CHANGELOG et tutoriel en fragments, contrôles communs glpi-plugin-security
  v1.9.1.
- Fiche du catalogue de la marketplace (`finops.xml`), logo et ébauche d'annonce pour le forum GLPI
  (`docs/forum-announcement.md`).

- **Source Sangfor HCI par Sangfor SCP** (issue #11) : lecture seule de l'API OpenAPI de Sangfor
  Cloud Platform 6.3.0 ou plus, sur clic depuis Gestion > FinOps > Import (« Lire maintenant »).
  Nœuds (`/janus/20180725/hosts`) et machines virtuelles avec leurs allocations : vCPU, mémoire,
  disque, état, nœud (`/janus/20180725/servers`, toutes les pages). Format tolérant : plusieurs noms
  de champs acceptés pour chaque valeur, VM sans identifiant écartées et comptées.
- **Grille de prix par plateforme** (prix mensuel d'un vCPU, d'un Go de mémoire, d'un Go de disque,
  devise) : Sangfor ne facture pas à l'usage, le plugin calcule une ligne de coût par VM et par mois
  (vCPU et mémoire comptés si la VM n'est pas éteinte, disque toujours). La première lecture du mois
  fixe le coût du mois ; relire ne crée aucun doublon. Grille à 0 : inventaire sans coût.
- **Page d'inventaire** d'une plateforme : nœuds, VM, totaux alloués, coût du mois et rattachement
  de chaque VM à un ordinateur de GLPI, proposé par UUID puis par nom et validé par un clic (rien
  n'est rattaché tout seul).
- Plateformes gérées dans la configuration du plugin, onglet « Sources de coûts » : nom, entité,
  adresse, identifiant, mot de passe, certificat auto-signé, grille de prix.

- **Import CSV générique des coûts** (issue #2) : Gestion > FinOps > Import. Fichier au format commun
  (date, fournisseur, compte ou abonnement, service, ressource, coût, devise, étiquettes ; synonymes
  de colonnes acceptés, séparateur virgule, point-virgule ou tabulation), dans une entité choisie.
  Aperçu avant écriture (lignes nouvelles, déjà importées, rejetées avec leur numéro et leur raison),
  import rejouable sans doublon, journal des imports et suppression d'un import avec ses lignes.
- **Coûts par fournisseur et par mois** sur la page d'accueil, une table par devise (jamais
  d'addition entre devises), avec les chiffres clés (lignes, ressources, ressources non rattachées,
  dernier import).
- **Ressources et rattachement manuel** : Gestion > FinOps > Ressources liste chaque ressource
  facturée avec son coût ; elle se rattache à un ordinateur, une application ou un matériel réseau
  de son entité, qui reçoit un onglet « FinOps » (ressources et coût par mois).
- Droits du plugin : lire, importer, rattacher, supprimer un import.

- **Source OVHcloud** (issue #26) : lecture seule de l'API OVHcloud, région Europe ou Canada, sur
  clic depuis Gestion > FinOps > Import (« Lire maintenant »). Factures (`/me/bill` et leurs
  détails) et consommation par ressource des projets Public Cloud listés
  (`/cloud/project/{id}/usage/history`, périodes closes) ; les lignes de facture d'un projet listé
  sont écartées pour ne pas compter deux fois. Les coûts vont dans les mêmes tables que l'import CSV
  (même journal, mêmes ressources, aucun doublon d'une lecture à l'autre).
- Comptes OVHcloud gérés dans la configuration du plugin, onglet « Sources de coûts » : nom, entité,
  région, projets, nombre de mois lus ; état de la dernière lecture (réussie, en échec avec son
  motif, date de la dernière réussite).

### Security

- Identifiant et mot de passe chiffrés par GLPI, jamais réaffichés ; mot de passe envoyé chiffré
  en RSA avec la clé publique de SCP, puis jeton. Seule l'adresse configurée est appelée (https
  obligatoire, aucune redirection suivie, aucune adresse reprise d'une réponse) ; le seul POST est
  l'authentification.
- Certificat de SCP vérifié par défaut ; un certificat auto-signé n'est accepté que si
  l'administrateur coche l'option de la plateforme, signalée par un badge.
- Une lecture en échec n'écrit rien (ni inventaire ni coût) et garde la lecture précédente ; le
  message affiché ne reprend ni les secrets ni le texte renvoyé par SCP.

- Lecture sûre des fichiers de coûts : taille bornée par un réglage avant toute lecture, extension
  et type réel vérifiés, fichier binaire ou contenant du code refusé, nombre de lignes et de colonnes
  borné, cellules nettoyées et tronquées, dates et montants validés ; fichier en attente stocké sous
  un nom aléatoire et rattaché à la session. Tests avec des fichiers piégés, matrice d'accès et test
  XSS de bout en bout (`tests/security/*.d/2-cost-import.*`).

- Clés OVHcloud (application key, application secret, consumer key) chiffrées par GLPI, jamais
  réaffichées (un champ laissé vide garde la clé) ; requêtes GET signées, sans redirection, proxy
  de GLPI, nombre d'appels borné. Gérer les comptes exige le droit de configuration de GLPI ; lire,
  le droit d'import du plugin et l'accès à l'entité du compte.
- Une lecture en échec n'écrit aucune ligne et garde la lecture précédente ; le message affiché ne
  reprend ni les clés ni le texte renvoyé par OVHcloud.


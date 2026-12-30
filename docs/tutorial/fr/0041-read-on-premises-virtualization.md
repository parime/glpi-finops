### Chiffrer la virtualisation sur site (Proxmox VE, Hyper-V, VMware vSphere)

Le plugin lit les machines virtuelles et leurs allocations (vCPU, mémoire, disque), puis calcule leur
coût d'après vos prix. Il ne démarre, n'arrête et ne modifie jamais rien.

1. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Virtualisation sur site** :
   ajouter une plateforme, avec un nom, une entité et une **grille de prix par mois** (un vCPU, 1 Go de
   mémoire, 1 Go de disque). Un champ vide est un prix absent : les machines qui en ont besoin sont
   signalées et n'ont pas de coût. Écrire 0 pour ce qui est gratuit.
   - **Proxmox VE** : un jeton d'API avec le rôle **PVEAuditor** (les commandes `pveum` sont à l'écran).
     Machines virtuelles et conteneurs LXC sont lus, pas les modèles.
   - **VMware vSphere** (vCenter 7.0 ou plus) : un compte avec le rôle prédéfini **Lecture seule**. L'API
     de vCenter ne dit pas quelles machines sont des modèles : si l'inventaire en montre, retirer au
     compte le droit de les lire, ou importer le fichier CSV de la commande PowerCLI, qui les écarte.
   - **Hyper-V** : aucun compte. Un fichier CSV est importé (étape 3).
2. Cliquer sur **Tester la connexion**. L'identifiant et le secret sont chiffrés par GLPI et jamais
   réaffichés ; changer d'adresse oblige à les saisir de nouveau. Laisser **Accepter un certificat
   auto-signé** décoché si possible : installer l'autorité du certificat sur le serveur GLPI est plus sûr.
3. **Gestion > FinOps > Import**, carte **Lire la virtualisation sur site** :
   - **Lire maintenant** pour Proxmox VE et vSphere ;
   - pour Hyper-V, ouvrir **Commande PowerShell qui produit le fichier CSV**, la lancer sur chaque hôte
     en administrateur, puis choisir le fichier et **Importer le fichier**. Le coût est celui du jour où
     la commande a été lancée. La mémoire comptée est la mémoire de démarrage.
4. Pour un coût **chaque jour**, cocher **La lire chaque jour** et activer l'action automatique
   `virtplatforms` (**Configuration > Actions automatiques**, désactivée au départ). Pour un fichier CSV,
   planifier la commande et importer un fichier par jour.
5. Dans l'inventaire, vérifier les machines **sans coût** et les **jours sans coût**, puis rattacher
   chaque machine à l'ordinateur proposé (même UUID, sinon même nom).
6. Au besoin, donner des **prix par hôte ou par cluster** (carte de l'étape 1) : l'hôte passe en premier,
   puis le cluster, puis la plateforme.

**Règles de calcul**

- Coût d'un jour = allocations x prix par mois / nombre de jours du mois. Une ligne par machine et par jour lu.
- Une machine éteinte, enregistrée ou suspendue au moment de la lecture ne coûte que son disque.
- Un jour sans lecture n'a pas de coût : il est annoncé, jamais estimé.
- Relire le même jour corrige les montants sans doublon ; un mois clos ne change pas.

**Ne pas compter deux fois** : le prix d'achat des hôtes n'est pas ajouté par le plugin, leur
amortissement est donc à mettre dans vos prix. Laisser de côté les contrats de support et les licences
déjà comptés dans **Contrats et licences**. Si un cluster Kubernetes lu par OpenCost tourne sur ces
machines, garder pour lui le choix « seulement les répartir ».

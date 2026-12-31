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

### Fixed

- **Sangfor SCP** : un certificat non reconnu est annoncé comme tel, et non plus comme une plateforme injoignable.

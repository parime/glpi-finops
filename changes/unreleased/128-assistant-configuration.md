### Added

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

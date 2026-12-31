# Déclaration d'accessibilité de FinOps

[English version](ACCESSIBILITY.en.md)

Cette déclaration porte sur le plugin FinOps pour GLPI 11 et GLPI 12 : ses écrans (Gestion > FinOps), sa
page de configuration et ses onglets sur les fiches de GLPI. Elle suit
l'issue [#272](https://github.com/parime/glpi-finops/issues/272).

## État de conformité

Le niveau **visé** est le niveau **AA** du RGAA 4.1 et des WCAG 2.2. La conformité **n'est pas établie** :
aucun audit des 106 critères du RGAA n'a été mené, et aucun taux n'est donc annoncé.

Ce qui suit vient de **mesures automatiques** et de la relecture de captures d'écran. Ces mesures ne
détectent qu'une partie des défauts possibles : un écran sans défaut mesuré n'est pas forcément conforme.

## Ce qui a été vérifié

Mesures de décembre 2026, GLPI 12.0.2, compte super-administrateur, interface en anglais, jeu de données
fictif des tests de sécurité. 95 écrans : pages du plugin avec leurs filtres et leurs fiches, onglets de la
configuration, onglets FinOps d'un contrat, d'un ticket, d'un fournisseur, d'un budget, d'une application,
d'un profil, d'un ordinateur et d'un projet.

| Mesure | Avant | Après |
|---|---|---|
| Écrans sans défaut axe-core, thème clair (`auror`) | 65 sur 95 | 94 sur 95 |
| Écrans sans défaut axe-core, thème sombre (`midnight`) | 64 sur 95 | 95 sur 95 |
| Écrans qui défilent dans les deux sens à 320 px | 32 | 0 |
| Écrans dont un tableau large ne s'atteint pas au clavier | 27 | 0 |
| Champs obligatoires refusés sans message relié | 143 sur 143 | 0 |
| Textes d'aide reliés à aucun champ | 766 sur 766 | 4 sur 766 |

Le défaut restant en thème clair est dans l'en-tête de fiche dessiné par GLPI.

- **Zoom de 200 %** : simulé par une fenêtre de 720 px, soit la moitié de 1440 px. Aucun écran ne déborde.
- **Clavier** : la touche Tab parcourt jusqu'à 70 éléments par écran. Aucun piège, et le focus est visible
  sur chaque élément du plugin.
- **Erreurs de saisie** : un champ refusé par le navigateur porte `aria-invalid` et un message écrit
  dessous, relié par `aria-describedby`, retiré dès que la valeur convient.
- **Infobulles** : l'explication s'affiche aussi au clavier et se ferme avec Échap.
- **Titres** : chaque page a son propre titre, et les niveaux annoncés ne sautent pas.
- **Graphiques** : les écrans du plugin n'en dessinent pas. Leurs chiffres sont dans des tableaux, et chaque
  barre de progression a un nom et sa valeur écrite à côté.
- **GLPI 11.0.13** : mêmes mesures sur 96 écrans, dernière version du plugin. Sans défaut axe-core :
  94 en thème clair, 95 en thème sombre. Les défauts restants viennent de GLPI (en-tête de fiche, grille des
  droits d'un profil). Aucun défilement dans les deux sens à 320 px.

## Défauts connus

### Dans le plugin

- **Erreurs signalées par le serveur** : elles s'affichent dans une notification de GLPI, sans lien avec le
  champ en cause.
- **Compléments posés par script** (`public/js/finops-a11y.js`) : sans JavaScript, il manque la portée des
  en-têtes de tableau, le lien des aides et des erreurs, le titre de niveau 1 et les infobulles au clavier.
- **Remarques générales** sous un formulaire ou un tableau de plus de trois champs : elles ne sont reliées à
  aucun champ en particulier.

### Dans le cœur de GLPI

Ces éléments ne se corrigent pas dans le plugin. Les mesures excluent l'en-tête, le menu, la barre
d'onglets des fiches, les listes déroulantes select2, les champs de date et les tableaux de bord.

- Nom de l'objet dans l'en-tête des fiches : contraste de 4,1:1 en thème clair.
- Grille des droits d'un profil sous GLPI 11 : cases à cocher sans libellé.
- Boutons « i » et « + » des listes déroulantes, menu d'actions et bouton de retour des fiches : focus peu
  visible.
- Cartes FinOps du tableau de bord de GLPI : GLPI dessine leurs graphiques. Les mêmes chiffres sont en
  tableau dans les écrans du plugin.

## Ce qui n'a pas été vérifié

- **Lecteur d'écran réel** (NVDA, JAWS, VoiceOver) : aucun essai. Les liens entre champs, aides et erreurs
  sont contrôlés dans la page, pas à l'écoute.
- **Essai par une personne concernée**, commande vocale, agrandisseur d'écran.
- **Vue client** de l'interface simplifiée (forfaits de temps), et comptes aux droits limités.
- **Autres palettes** de GLPI que `auror` et `midnight`, et contraste des boutons survolés ou enfoncés.
- **Autres navigateurs** que Chromium, autres langues que l'anglais.
- **Documents produits** : relevé PDF, exports CSV, courriels.

## Méthode

- **axe-core 4.10.3** (empreinte vérifiée), dans Chromium (image Playwright 1.57.0), fenêtre de
  1440 x 1000 pixels. Règles WCAG 2.0, 2.1 et 2.2 A et AA, et bonnes pratiques.
- **En intégration continue**, le [contrôle commun](https://github.com/parime/glpi-plugin-security) ouvre
  toutes les pages et refuse un défaut axe-core grave (WCAG 2.1 A et AA, palette par défaut).
- **Test des gabarits** : `tests/Unit/AccessibilityTemplatesTest.php` refuse un bouton sans nom, un en-tête
  vide, un tableau sans cadre défilant ou une barre de progression sans nom.
  `tests/Unit/ScreenContrastTest.php` contrôle les couleurs.

## Signaler un défaut

Ouvrez une issue sur [GitHub](https://github.com/parime/glpi-finops/issues) avec l'étiquette
`accessibility`. Indiquez la page, le navigateur et, si vous en utilisez une, l'aide technique (lecteur
d'écran, agrandisseur, commande vocale).

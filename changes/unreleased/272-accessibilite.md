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

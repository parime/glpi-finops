# FinOps accessibility statement

[Version française](ACCESSIBILITY.md)

This statement covers the FinOps plugin for GLPI 11 and GLPI 12: its screens (Management > FinOps), its
configuration page and its tabs on GLPI items. It follows
issue [#272](https://github.com/parime/glpi-finops/issues/272).

## Conformance status

The **target** is level **AA** of WCAG 2.2 and of the French RGAA 4.1. Conformance is **not established**:
the 106 RGAA criteria have not been audited, so no rate is given.

What follows comes from **automatic measurements** and from reading screenshots. These measurements only
find part of the possible defects: a screen with no measured defect is not necessarily conformant.

## What was checked

Measured in December 2026 on GLPI 12.0.2, with a super-administrator account, the English interface and the
fictitious data of the security tests. 95 screens: plugin pages with their filters and records,
configuration tabs, and the FinOps tabs of a contract, ticket, supplier, budget, appliance, profile,
computer and project.

| Measurement | Before | After |
|---|---|---|
| Screens without axe-core defect, light theme (`auror`) | 65 of 95 | 94 of 95 |
| Screens without axe-core defect, dark theme (`midnight`) | 64 of 95 | 95 of 95 |
| Screens scrolling in both directions at 320 px | 32 | 0 |
| Screens with a wide table out of keyboard reach | 27 | 0 |
| Rejected required fields without a linked message | 143 of 143 | 0 |
| Hints linked to no field | 766 of 766 | 4 of 766 |

The remaining defect in the light theme is in the item header drawn by GLPI.

- **200% zoom**: simulated with a 720 px window, half of 1440 px. No screen overflows.
- **Keyboard**: the Tab key goes through up to 70 elements per screen. No trap, and focus is visible on every
  element of the plugin.
- **Input errors**: a field rejected by the browser gets `aria-invalid` and a message written under it,
  linked by `aria-describedby` and removed as soon as the value is valid.
- **Tooltips**: the explanation also shows from the keyboard and closes with Escape.
- **Titles**: each page has its own title, and announced heading levels are not skipped.
- **Charts**: the plugin screens draw none. Their figures are in tables, and each progress bar has a name and
  its value written next to it.
- **GLPI 11.0.13**: same measurements on 96 screens, latest version of the plugin. Without axe-core defect:
  94 in the light theme, 95 in the dark theme. The remaining defects come from GLPI (item header, rights grid
  of a profile). No scrolling in both directions at 320 px.

## Known defects

### In the plugin

- **Errors reported by the server**: shown in a GLPI notification, not linked to the field concerned.
- **Additions made by script** (`public/js/finops-a11y.js`): without JavaScript, the scope of table headers,
  the links of hints and errors, the level 1 heading and keyboard tooltips are missing.
- **General remarks** under a form or table of more than three fields: linked to no field in particular.

### In the GLPI core

These elements cannot be fixed in the plugin. The measurements exclude the header, the menu, the tab bar of
items, select2 lists, date fields and dashboards.

- Name of the object in the item header: contrast of 4.1:1 in the light theme.
- Rights grid of a profile on GLPI 11: checkboxes without a label.
- "i" and "+" buttons of dropdown lists, actions menu and back button of items: focus hard to see.
- FinOps cards of the GLPI dashboard: GLPI draws their charts. The same figures are in tables in the plugin
  screens.

## What was not checked

- **Real screen reader** (NVDA, JAWS, VoiceOver): not tried. The links between fields, hints and errors are
  checked in the page, not by listening.
- **Trial by a person concerned**, voice control, screen magnifier.
- **Customer view** of the simplified interface (time credits), and accounts with limited rights.
- **GLPI palettes** other than `auror` and `midnight`, and contrast of hovered or pressed buttons.
- **Browsers** other than Chromium, languages other than English.
- **Documents produced**: PDF statement, CSV exports, emails.

## Method

- **axe-core 4.10.3** (checksum verified), in Chromium (Playwright 1.57.0 image), 1440 x 1000 pixel window.
  WCAG 2.0, 2.1 and 2.2 A and AA rules, and best practices.
- **In continuous integration**, the [common check](https://github.com/parime/glpi-plugin-security) opens
  every page and rejects a serious axe-core defect (WCAG 2.1 A and AA, default palette).
- **Template test**: `tests/Unit/AccessibilityTemplatesTest.php` rejects a button without a name, an empty
  header, a table without a scrolling frame or a progress bar without a name.
  `tests/Unit/ScreenContrastTest.php` checks the colours.

## Report a defect

Open an issue on [GitHub](https://github.com/parime/glpi-finops/issues) with the `accessibility` label. Give
the page, the browser and, if you use one, the assistive technology (screen reader, magnifier, voice
control).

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
- **Accessibilité** : des textes d'aide placés sous une liste déroulante sont reliés à leur champ, et certains tableaux
  ne font plus défiler toute la page sur un écran de 320 pixels.

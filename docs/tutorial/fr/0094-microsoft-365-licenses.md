### Trouver les licences Microsoft 365 payées et non utilisées

1. Dans le centre d'administration Microsoft Entra, **Inscriptions d'applications** : inscrire une
   application réservée à GLPI, puis lui créer un secret client (**Certificats et secrets**, colonne
   **Valeur**, affichée une seule fois). Noter la date d'expiration du secret.
2. **API autorisées > Ajouter une autorisation > Microsoft Graph > Autorisations d'application**, puis
   **Accorder le consentement d'administrateur**. Ces deux autorisations ne permettent que de lire :
   - `LicenseAssignment.Read.All`, la seule obligatoire : licences achetées, attribuées et suspendues ;
   - `User.Read.All`, **facultative** : licences encore attribuées à des comptes désactivés. Elle
     permet à l'application de lire les fiches des utilisateurs ; ne l'accorder que si ce chiffre est
     utile.
3. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Licences Microsoft 365
   (Microsoft Graph)** : **Ajouter un locataire Microsoft 365**. Donner un nom, l'entité, l'ID de
   l'annuaire (locataire), l'ID de l'application (client) et le secret. Cocher **Compter aussi les
   licences des comptes désactivés** seulement avec la seconde autorisation. **Tester la connexion**.
4. **Gestion > FinOps > Optimisation**, bouton **Licences Microsoft 365**, puis **Lire les licences**.
   Un tableau montre, par produit, les licences achetées, attribuées, disponibles et suspendues. Une
   donnée que Microsoft n'a pas donnée s'affiche **Non vérifié**, jamais zéro.
5. **Donner le prix** de chaque produit : le saisir comme sur la facture (par mois ou par an), ou le
   reprendre d'un contrat GLPI. Avec un contrat, ses lignes de coût en cours, qui ont une date de début
   et une date de fin, sont ramenées à un mois puis divisées par le nombre de licences achetées. Le
   contrat ne doit couvrir que ce produit.
6. La page affiche l'économie mensuelle estimée, une ligne par devise. Elle n'est obtenue que si
   l'organisation achète moins de licences au prochain renouvellement.
7. **Créer un ticket** crée, sur ce clic seulement, un ticket de revue prérempli. **Suivre les
   décisions** ouvre les recommandations : les retenir ou les écarter avec un motif (exemple fictif :
   « licences gardées pour les recrutements de janvier »).

Bon à savoir :

- Le plugin ne retire jamais une licence et ne modifie aucun compte.
- Il n'enregistre que des nombres : aucun nom, aucune adresse, aucune liste de comptes.
- Ces montants ne sont **pas ajoutés aux totaux de coûts** : la facture Microsoft est peut-être déjà
  importée, et la même licence compterait deux fois.
- Un compte désactivé peut garder sa licence volontairement (préavis, boîte partagée) : vérifier avant
  d'agir.
- Pour une lecture chaque jour, cocher **Lu par la tâche planifiée**, puis activer la tâche `m365licenses` dans
  **Configuration > Actions automatiques**.
- Seul le service Microsoft mondial est lu (`login.microsoftonline.com` et `graph.microsoft.com`), pas
  les clouds nationaux.

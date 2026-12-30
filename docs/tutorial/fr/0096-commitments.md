### Suivre les réservations et les plans d'économies

1. Importez dans **Gestion > FinOps > Import** un **AWS Cost and Usage Report**, un export de coûts **Azure**
   ou un export **FOCUS**. Un fichier importé avant la version qui apporte cette page est à supprimer du
   journal des imports, puis à importer de nouveau.
2. Ouvrez **Gestion > FinOps > Optimisation**, puis **Engagements**.
3. Regardez dans l'ordre :
   - **Échéances** : les engagements qui se terminent bientôt. **Créer le contrat dans GLPI** prépare un contrat
     qui porte la date de fin ; il faut avoir le droit de créer un contrat. Rien n'est créé sans ce clic.
   - **Utilisation** : ce que vous avez réservé et qui a servi. Un montant inutilisé élevé est de l'argent perdu.
   - **Couverture** : la part de votre usage qui passe par un engagement, service par service.

À savoir :

- **Absent de l'export** veut dire que le fichier ne donne pas l'information, pas que la valeur est nulle. Pour
  Azure, l'utilisation demande l'export des coûts **amortis**.
- Seul l'export AWS donne la date de fin. Pour Azure et FOCUS, vérifiez-la auprès du fournisseur.
- La couverture compte tout l'usage d'un service, même ce qu'aucun engagement ne peut couvrir : elle peut être
  plus basse que dans la console du fournisseur.

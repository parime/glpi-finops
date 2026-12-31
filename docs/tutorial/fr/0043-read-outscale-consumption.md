### Lire la consommation OUTSCALE

1. Chez OUTSCALE, créer un **utilisateur EIM** dont la politique n'autorise que l'action
   `api:ReadConsumptionAccount`, puis une **clé d'accès** pour cet utilisateur
   ([guide d'OUTSCALE](https://docs.outscale.com/en/userguide/Tutorial-Getting-Your-Consumption-Using-an-EIM-User.html)).
   Noter l'identifiant de la clé, la clé secrète et la région du compte.
2. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Comptes OUTSCALE** : ajouter
   un compte, avec un nom, l'entité, la région, les deux clés et le nombre de mois lus. Pour un compte
   payeur, **Lire aussi les comptes liés** ajoute leur consommation. **Tester la connexion** vérifie la clé
   sans rien importer. Les clés sont chiffrées par GLPI et ne sont plus jamais affichées ; des champs vides
   les gardent. Changer de région demande de les ressaisir.
3. **Gestion > FinOps > Import**, carte **Lire depuis OUTSCALE** : cliquer sur **Lire maintenant**. Le numéro
   de compte OUTSCALE arrive en compte, le service (`TinaOS-FCU`, `TinaOS-OSU`...) en service, et la machine
   ou le volume en ressource.
4. **Gestion > FinOps > Ressources** : rattacher chaque ressource à son matériel ou à son application.
5. À savoir : la lecture s'arrête à hier et donne un total par mois et par ressource, sans détail par jour ;
   ces cumuls sont écartés de la détection d'anomalies. Le mois en cours est corrigé à chaque lecture ; un
   mois clos ne change jamais. Si OUTSCALE n'a pas encore calculé les derniers jours, la lecture s'arrête au
   dernier jour disponible et l'indique.
6. Prix : seuls les prix et la monnaie donnés par OUTSCALE sont repris. Une ligne sans prix est comptée et
   écartée, jamais estimée ; sans monnaie, rien n'est importé. OUTSCALE donne ces montants à titre
   d'information : seule la facture fait foi. Pour un montant manquant, importer les chiffres de la facture
   avec le format **CSV générique**.
7. Cette source suit la documentation officielle d'OUTSCALE ; elle n'a **pas encore été essayée avec un vrai
   compte**. Comparer le premier mois lu à la facture, et signaler tout écart sur GitHub.

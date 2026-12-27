### Lire les coûts Azure par l'API Cost Management

1. Dans le centre d'administration Microsoft Entra, **Inscriptions d'applications** : inscrire une
   application réservée à GLPI, puis lui créer un secret client (**Certificats et secrets**, colonne
   **Valeur**, affichée une seule fois). Noter la date d'expiration du secret.
2. Dans le portail Azure, sur l'abonnement : **Contrôle d'accès (IAM) > Ajouter une attribution de
   rôle**, rôle **Cost Management Reader**, attribué à cette application. Ce rôle permet seulement de
   lire les coûts : le plugin ne modifie jamais rien dans Azure. L'API Cost Details couvre les
   abonnements Enterprise Agreement et Microsoft Customer Agreement ; pour les autres, importer le
   fichier d'export.
3. **Configuration > Plugins > FinOps**, onglet **Sources de coûts**, carte **Abonnements Azure (API
   Cost Management)** : **Ajouter un abonnement Azure**, donner un nom, l'entité, l'ID d'abonnement,
   l'ID de l'annuaire (locataire), l'ID d'application (client), le secret, le coût lu (réel ou
   amorti, le même que pour les fichiers d'export), le nombre de mois et le nombre d'appels permis
   par lecture. Le secret est chiffré par GLPI et n'est plus jamais affiché ; un champ vide le garde.
   **Tester la connexion** vérifie le principal de service et son rôle.
4. **Gestion > FinOps > Import**, carte **Lire depuis Azure Cost Management** : cliquer sur **Lire
   maintenant**. Azure prépare un rapport par mois terminé (souvent en une minute environ) ; s'il
   n'est pas encore prêt, le message indique quand cliquer de nouveau, et le rapport est alors
   récupéré sans être redemandé. Les lignes arrivent avec les mêmes colonnes que le fichier d'export
   Azure.
5. Un mois est lu une fois terminé depuis 5 jours, puis n'est plus jamais redemandé. Un mois déjà
   importé d'un fichier d'export pour le même abonnement est écarté, pour ne pas compter deux fois
   les mêmes coûts.
6. Facultatif : cocher **Lu par la tâche planifiée**, puis activer la tâche `azurecostdetails` dans
   **Configuration > Actions automatiques** (désactivée à l'installation). Elle n'appelle Azure que
   pour un mois terminé pas encore lu, ou pour suivre un rapport en préparation.

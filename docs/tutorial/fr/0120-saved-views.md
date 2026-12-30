### Enregistrer une vue des coûts et la recevoir par courriel

1. Ouvrez **Gestion > FinOps > Coûts**, puis **Vues enregistrées**, et cliquez sur **Nouvelle vue**.
2. Donnez un nom, choisissez la période (mois en cours, mois précédent ou 12 derniers mois), le
   regroupement et, si besoin, un fournisseur, un compte ou un service. La période avance toute seule.
3. La vue reste personnelle, sauf si vous choisissez un groupe. Partager une vue ou l'envoyer à
   d'autres demande le droit **Rattacher des ressources aux actifs, gérer les budgets** du plugin.
4. Dans **Envoyer par courriel**, choisissez **Chaque semaine**, **Chaque mois** ou **À la clôture du
   mois précédent** (clôture faite dans l'onglet **Répartition**). Ajoutez ensuite des personnes ou des
   groupes : vous êtes le premier destinataire.
5. Un administrateur active une fois l'envoi : **Configuration > Actions automatiques**, action
   **costviewreports**. Le texte du message se règle dans **Configuration > Notifications**, modèle
   « FinOps - Cost view report ».

Chaque personne reçoit seulement les coûts des entités qu'elle peut lire, calculés au moment de l'envoi.
Un compte désactivé ou sans droit ne reçoit rien. Une même période n'est jamais envoyée deux fois : le
**journal des envois** de la vue dit ce qui est parti, et pourquoi le reste ne l'est pas. Le message
contient les 50 premières lignes ; la vue complète et son fichier CSV s'ouvrent dans GLPI.

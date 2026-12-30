### Suivre les coûts du support et facturer le temps passé

1. **Configuration > Plugins > FinOps**, onglet **Support** : indiquez le tarif horaire par défaut, le
   tarif propre à certains techniciens et les catégories de tâches non facturées (déplacements,
   formation interne...). Tarif vide : la tâche est listée sans montant ; 0 : gratuit.
2. **Gestion > FinOps > Coûts**, bouton **Coûts du support** : choisissez les mois et le regroupement
   (entité, catégorie, groupe, technicien, demandeur ou type). Le tableau additionne les coûts saisis
   dans l'onglet **Coûts** des tickets, problèmes et changements ; le temps des tâches est affiché à
   côté, sans y être ajouté. Un tiret signifie « rien de saisi ».
3. Bouton **Temps passé par client** : choisissez le client (une entité) et le mois. Chaque tâche de
   ticket a sa ligne et son état : à facturer, couverte par un forfait de temps, catégorie non
   facturée... Corrigez dans GLPI les tâches sans durée signalées en haut de page.
4. **Exporter le relevé (CSV)** donne le détail à joindre à la facture ; **Exporter pour la
   comptabilité** utilise le format réglé pour l'export comptable.
5. Le mois terminé, **Clore le mois** fige les lignes : une modification ultérieure dans GLPI ne change
   plus le relevé et une tâche close n'est jamais facturée deux fois. **Rouvrir** relit GLPI.
6. Dans l'onglet **Répartition**, cochez **Ajouter les coûts du support** pour les inclure dans le
   showback par entité ou par centre de coût.

Vous ne voyez que ce que vos droits GLPI laissent lire : un relevé partiel est signalé et ne peut être
ni clos ni envoyé en comptabilité.

### Facturer un déplacement, traiter les tickets hors contrat et écrire les coûts dans les tickets

1. **Gestion > FinOps > Coûts > Coûts du support > Temps passé par client**, choisir le client et le mois.
   Dans **Frais forfaitaires du mois**, ouvrir **Ajouter un frais forfaitaire** : date, type (déplacement,
   mise en route, autre), description, montant et, si besoin, numéro du ticket. Le frais s'ajoute au
   montant à facturer, au **PDF avec tarifs et montants** et à l'export comptable du relevé. Une fois le mois
   clos, il ne change plus : rouvrir le mois pour le corriger.
2. Bouton **Tickets hors contrat** de la même page : les tickets dont le temps n'est couvert par aucun
   forfait, avec la raison (aucun contrat lié, ou contrat sans forfait à ces dates) et les forfaits qui
   pourraient convenir. Lier le ticket au bon contrat (onglet **Contrats** du ticket), ajouter un forfait au
   contrat, ou facturer le temps à part.
3. Pour retrouver le temps décompté dans l'onglet **Coûts** des tickets : page de configuration du plugin,
   onglet **Support**, cocher **Écrire les coûts de ticket à partir des forfaits de temps** (désactivé par
   défaut). Ouvrir ensuite un forfait : la carte **Coûts des tickets dans GLPI** annonce ce qui sera ajouté,
   mis à jour ou retiré, puis **Écrire les coûts dans les tickets** le fait. Relancer après un changement met
   les coûts à jour, sans doublon.

Un coût saisi ou modifié à la main n'est jamais touché. Un ticket qui porte déjà un tel coût avec une durée est
laissé tel quel, pour ne pas compter son temps deux fois. Il faut les droits de GLPI sur les tickets et leurs
coûts. Retirer les coûts avant de supprimer un forfait ou de désinstaller le plugin : sinon ils restent dans
les tickets et sont ensuite considérés comme saisis à la main.

Un forfait posé sur le contrat d'une entité parente ne vaut pas de lui-même pour les entités filles : un ticket
d'une entité fille ne le consomme que s'il est lié à ce contrat. Pour donner ses propres heures à une entité
fille, y créer un contrat et un forfait.

### Added

- **Coûts de l'IA générative** (issue #171). Nouvelle source en lecture seule : les coûts quotidiens
  d'OpenAI (API Costs) et d'Anthropic (Usage and Cost Analytics API, en bêta) arrivent par projet,
  modèle et clé d'API, dans la monnaie du fournisseur. Rien n'est lu sans un clic sur **Lire
  maintenant** ; aucune requête ni réponse d'IA n'est lue. La clé d'administration est chiffrée par
  GLPI, jamais réaffichée. Relire ne crée pas de doublon et corrige un montant révisé par le
  fournisseur, sauf dans un mois clos. Chaque clé d'API ou projet se rattache à une application de
  GLPI ; budgets, anomalies, prévisions et centres de coût s'appliquent comme pour le cloud. L'écran dit
  ce que le fournisseur ne donne pas (noms, clé de certains coûts).

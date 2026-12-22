### Security

- **Comptes OVHcloud et Sangfor : secrets repris au changement de clé de GLPI** (PR #122). Les clés
  OVHcloud et l'identifiant et le mot de passe Sangfor sont chiffrés par la clé de GLPI ; leurs
  colonnes sont désormais déclarées à GLPI, si bien que la commande de changement de clé
  (`glpi:security:change_key`) les rechiffre comme les autres secrets. Sans cela, les lectures
  échouaient après un changement de clé. Si la clé de GLPI a déjà été changée depuis
  l'enregistrement d'un compte, saisissez à nouveau ses secrets.

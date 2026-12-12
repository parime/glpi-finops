### Security

- **Alertes de sécurité SonarQube Cloud** (issue #85) : les quatre alertes encore ouvertes sont des
  faux positifs, justifiés dans le code. Signature SHA1 et remplissage RSA PKCS#1 v1.5 imposés par
  les API OVHcloud et Sangfor SCP ; schéma `http://` de l'adresse du proxy de GLPI, comme dans le
  cœur GLPI (le trafic HTTPS passe dans un tunnel CONNECT, chiffré de bout en bout). L'adresse du
  proxy, jusqu'ici construite deux fois, est calculée à un seul endroit et testée.

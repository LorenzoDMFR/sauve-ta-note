# Sauve Ta Note

Site de tutorat entre étudiants, classe par classe (une classe = un groupe et une année, par exemple « FISA3C 2026-2027 ») :

- chacun voit le planning de sa classe, où les admins de la classe créent des créneaux de tutorat ;
- rien ne passe d'une classe à l'autre : matières, notions, tuteurs, demandes et fiches restent dans la classe ;
- un étudiant réserve un tuteur par matière en cochant les notions à travailler ;
- après la séance, le tuteur remplit une fiche (présence, durée, notions vues, avant / après) ;
- les admins suivent le tutorat : heures par tuteur et par élève, notions demandées et vues, fiches manquantes, statistiques ;
- les tuteurs téléchargent leur **attestation de tutorat** (PDF avec code de vérification) et les admins les **bilans de semestre** de leurs classes (PDF) ; les actions des admins sont gardées dans un **historique** ;
- le site s'**installe sur le téléphone** comme une application (manifeste, icônes, page hors connexion).

Symfony 7.4 LTS · PHP 8.4 · PostgreSQL 17 · Twig + un peu de JavaScript, sans framework front ni étape de compilation.

Réalisation : **Lorenzo DE MACEDO**, avec l'aide de Claude.

---

## Développer en local (tout dans Docker, rien à installer)

Prérequis : Docker. Tous les ports écoutent seulement sur `127.0.0.1`.

```bash
./dev start     # site http://127.0.0.1:8000 et mails http://127.0.0.1:8025 (Mailpit)
./dev reset     # recrée la base avec les données de démo
./dev test      # lance les tests
./dev stop      # arrête tout
./dev clean     # supprime conteneurs et base locale
```

Comptes de démo (le code de connexion s'affiche dans Mailpit) : `lea.martin@isen-ouest.yncrea.fr` (admin école, élève de FISA3C), `nina.prigent@…` (admin de FISA3C), `camille.robert@…` (admin de FISA3A), `prof.durand@…` (admin des deux classes).

Après une modification de `docker/php/Dockerfile` (par exemple l'extension GD pour les PDF), reconstruire l'image : `docker compose build php`.

---

## Mettre en ligne sur alwaysdata (offre Free)

### 1. Une seule fois

1. Crée un compte alwaysdata Free. Le nom du compte donne l'adresse : `https://<compte>.alwaysdata.net`.
2. **Environnement > PHP** : choisis PHP **8.4**. C'est la version utilisée en ligne de commande et par les tâches planifiées.
3. **Bases de données > PostgreSQL** : crée une base (par exemple `<compte>_app`) et un utilisateur.
4. **SSH** : active l'accès, connecte-toi, puis :

   ```bash
   git clone <url-du-dépôt> ~/app && cd ~/app
   nano .env.local          # contenu ci-dessous
   bin/deploy
   php bin/console app:admin:promote prenom.nom@isen-ouest.yncrea.fr
   ```

   Ensuite, sur le site (**Espace admin › Classes et admins**) : crée la classe (nom, année, adresse de son flux ICS) et nomme ses admins. Puis, si besoin : `php bin/console app:subjects:seed "FISA3C 2026-2027"`.

5. **Web > Sites** : modifie le site par défaut. Type **PHP**, version **8.4**, dossier racine **`/home/<compte>/app/public`**. Le `.htaccess` de `public/` est déjà prêt. Dans l'onglet **SSL**, coche **« Forcer HTTPS »**.
6. **Tâches planifiées**, type « Commande » :

   | Fréquence (cron) | Commande |
   | --- | --- |
   | `0 6-22 * * *` | `php /home/<compte>/app/bin/console app:planning:sync` |
   | `*/15 * * * *` | `php /home/<compte>/app/bin/console app:housekeeping` |
   | `30 3 * * *` | `pg_dump -Fc -h postgresql-<compte>.alwaysdata.net -U <utilisateur> <base> -f /home/<compte>/backup.tmp && mv /home/<compte>/backup.tmp /home/<compte>/backup-$(date +\%u).dump` |

   La forme `@hourly` est refusée par alwaysdata : écris la forme complète.

   Pour la sauvegarde, crée `~/.pgpass` avec la ligne `postgresql-<compte>.alwaysdata.net:5432:*:<utilisateur>:<mot de passe>`, puis lance `chmod 600 ~/.pgpass` (sinon le fichier est ignoré). La commande garde une sauvegarde par jour de la semaine et ne remplace la précédente que si le dump a réussi. Pour restaurer : `pg_restore`.

7. Connecte-toi sur le site avec ton adresse. Dans **Espace admin**, importe la liste des adresses de chaque classe (l'adresse décide de la classe de l'étudiant), puis crée les créneaux dans le planning (bouton « Mode admin »).

   **À la rentrée** : crée les nouvelles classes, importe leurs listes (une adresse encore dans une classe archivée de l'an dernier est déplacée, avec son compte), puis archive les anciennes classes.

### 2. Contenu de `.env.local` (jamais dans Git)

```dotenv
APP_ENV=prod
APP_SECRET=remplace-par-64-caracteres-aleatoires
DATABASE_URL="postgresql://UTILISATEUR:MOT_DE_PASSE@postgresql-COMPTE.alwaysdata.net:5432/COMPTE_app?serverVersion=17&charset=utf8"
# Adresse noreply créée dans alwaysdata (Emails > Adresses) ; « @ » s'écrit %40
MAILER_DSN="smtp://noreply%40COMPTE.alwaysdata.net:MOT_DE_PASSE_MAIL@smtp-COMPTE.alwaysdata.net:587"
MAILER_FROM="Sauve Ta Note <noreply@COMPTE.alwaysdata.net>"
# Optionnel : flux de la première classe, repris quand les classes ont été ajoutées.
# Ensuite, chaque classe a son flux dans Espace admin › Classes et admins.
PLANNING_ICS_URL="https://…/planning.ics"
DEFAULT_URI="https://COMPTE.alwaysdata.net"
TRUSTED_PROXIES=REMOTE_ADDR
TRUSTED_HOSTS='^COMPTE\.alwaysdata\.net$'
ALLOWLIST_ENABLED=true
```

Génère `APP_SECRET` avec `php -r "echo bin2hex(random_bytes(32));"`.

### 3. Mettre à jour le site

```bash
ssh <compte>@ssh-<compte>.alwaysdata.net
cd ~/app && bin/deploy
```

### Où lire les erreurs

Dans `~/app/var/log/prod-AAAA-MM-JJ.log` (un fichier par jour, 14 jours gardés), et dans `~/admin/logs/` pour Apache et les tâches planifiées.

### À compléter avant d'ouvrir le site à la classe

- Les mentions entre crochets dans `templates/page/privacy.html.twig` et `templates/page/legal.html.twig` : nom du responsable, adresse de contact, service d'envoi des mails.
- Envoyer un code de test vers 3 ou 4 boîtes ISEN et vérifier qu'il n'arrive pas dans les indésirables.

---

## Commandes utiles

| Commande | Rôle |
| --- | --- |
| `app:planning:sync` | Relit le flux ICS de chaque classe et signale les cours qui tombent sur un créneau |
| `app:housekeeping` | Fait expirer les demandes sans réponse, clôt les séances finies, rappelle les fiches à remplir, purge les vieilles données |
| `app:admin:promote <adresse> [--class="FISA3C 2026-2027"]` | Nomme un admin école, ou l'admin d'une classe avec `--class` |
| `app:subjects:seed "<classe>"` | Crée les matières par défaut dans une classe |
| `app:login-code <adresse>` | Affiche un code de connexion sans envoyer de mail (secours si la messagerie de l'école bloque les codes) |

L'architecture du code est décrite dans un document à part (`ARCHITECTURE.md`, hors de ce dépôt).

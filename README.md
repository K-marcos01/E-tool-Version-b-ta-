# E-Tool — Marketplace Artisanale

![PHP](https://img.shields.io/badge/PHP-8.3-777BB4?style=for-the-badge&logo=php&logoColor=white)
![PostgreSQL](https://img.shields.io/badge/PostgreSQL-16-4169E1?style=for-the-badge&logo=postgresql&logoColor=white)
![PDO](https://img.shields.io/badge/PDO-pdo__pgsql-5A67D8?style=for-the-badge)
![Apache](https://img.shields.io/badge/Apache-2.4-D22128?style=for-the-badge&logo=apache&logoColor=white)
![Docker](https://img.shields.io/badge/Docker-Compose-2496ED?style=for-the-badge&logo=docker&logoColor=white)
![GitHub Actions](https://img.shields.io/badge/GitHub%20Actions-CI%2FCD-2088FF?style=for-the-badge&logo=githubactions&logoColor=white)
![Tailwind CSS](https://img.shields.io/badge/Tailwind%20CSS-CDN-06B6D4?style=for-the-badge&logo=tailwindcss&logoColor=white)
![JavaScript](https://img.shields.io/badge/JavaScript-ES6+-F7DF1E?style=for-the-badge&logo=javascript&logoColor=black)

Application web full-stack de commerce artisanal développée en **PHP 8.3 natif (PDO)** et **PostgreSQL 16**, conteneurisée avec **Docker** et vérifiée par une pipeline **GitHub Actions**. Elle permet aux visiteurs de découvrir des boutiques et des produits artisanaux, aux utilisateurs de créer un compte et de gérer leur profil, de manipuler un panier, de passer des commandes transactionnelles avec reçu numérique et de contacter l'équipe ou les vendeurs.

---

## Sommaire

1. [Architecture et stack technique](#architecture-et-stack-technique)
2. [Structure du dépôt](#structure-du-dépôt)
3. [Modèle relationnel (`database/schema.sql`)](#modèle-relationnel-databaseschemasql)
4. [Sécurité, transactions et performance](#sécurité-transactions-et-performance)
5. [Démarrage rapide en local (Docker)](#démarrage-rapide-en-local-docker)
6. [Variables d'environnement](#variables-denvironnement)
7. [Tests automatisés et CI/CD](#tests-automatisés-et-cicd)
8. [Comptes de démonstration](#comptes-de-démonstration)
9. [Limites connues et pistes d'évolution](#limites-connues-et-pistes-dévolution)

---

## Architecture et stack technique

| Couche | Technologie | Rôle |
| :--- | :--- | :--- |
| **Back-End** | PHP 8.3 (`declare(strict_types=1)`) + Apache 2 | Authentification, sessions, panier, transactions commandes, profil, contact |
| **Base de données** | PostgreSQL 16 (Docker local / Neon cloud) | Persistance relationnelle, contraintes `CHECK`, clés étrangères, index |
| **Accès aux données** | PDO (`pdo_pgsql`) | Requêtes préparées natives (`ATTR_EMULATE_PREPARES => false`) |
| **Front-End** | HTML5, CSS3 modulaire, JavaScript ES6+, Tailwind CDN | Pages boutiques, filtres/tri/recherche, reçu imprimable, toast panier |
| **Conteneurisation** | Docker + Docker Compose | Build reproductible, `HEALTHCHECK` HTTP, exclusion via `.dockerignore` |
| **CI/CD** | GitHub Actions | Linting PHP, double exécution SQL (idempotence), tests PostgreSQL, smoke tests HTTP |

---

## Structure du dépôt

```text
.
├── .github/workflows/ci.yml   # Pipeline CI : linting, idempotence SQL, tests, Docker
├── .htaccess                  # Réécriture, en-têtes sécurité, blocage 403 dossiers sensibles
├── .dockerignore              # Exclusion des fichiers non nécessaires à l'image de prod
├── Dockerfile                 # Image PHP 8.3 + Apache + pdo_pgsql + HEALTHCHECK
├── docker-compose.yml         # Orchestration locale PostgreSQL 16 + application
├── health.php                 # Endpoint de santé (vérifie la connexion PDO)
├── auth-handler.php           # Inscription, connexion, déconnexion POST + CSRF
├── add-to-cart.php            # Ajout au panier JSON protégé par CSRF
├── config/
│   ├── db.php                 # Connexion PDO singleton depuis DATABASE_URL
│   ├── security.php           # Sessions sécurisées, e(), CSRF, safe_redirect_path()
│   └── order_service.php      # Transaction ACID, tri anti-deadlock, recalcul serveur
├── database/
│   └── schema.sql             # Schéma PostgreSQL 16 idempotent + jeu de données initial
├── Includes/
│   ├── Header.php             # Navbar, badge panier, meta csrf-token, menu utilisateur
│   └── Footerr.php            # Pied de page commun
├── Auth/                      # Pages Login.php / Register.php
├── files/                     # Home.php, Shop-detail.php, Orders.php, Profile.php, Contact.php, Shops-data.php
├── assets/                    # Feuilles CSS et scripts JS modulaires
├── Img/                       # Visuels boutiques, produits et logos
└── tests/
    └── run_tests.php          # Tests unitaires et d'intégration PostgreSQL 16
```

---

## Modèle relationnel (`database/schema.sql`)

Le script est conçu pour être **idempotent** (`CREATE TABLE IF NOT EXISTS`, `ON CONFLICT DO NOTHING`, resynchronisation des séquences via `setval`) afin de supporter les ré-exécutions sans doublons :

* **`users`** : comptes clients et vendeurs (`email` unique, `password_hash` bcrypt, `role` contrôlé par `CHECK`).
* **`categories`** : catégories de produits (`slug` unique).
* **`shops`** : boutiques rattachées à un vendeur (`user_id` → `users.id`, `ON DELETE CASCADE`).
* **`products`** : catalogue produits (`price >= 0`, `old_price >= 0`, `stock >= 0`, `rating` entre `0` et `5`).
* **`orders`** : commandes (`order_number` unique, `shipping_fee >= 0`, `status` validé par `CHECK`).
* **`order_items`** : lignes de commande (`order_id` en `ON DELETE CASCADE`, `product_id` en `ON DELETE RESTRICT` pour conserver l'historique).

---

## Sécurité, transactions et performance

* **Transactions ACID & anti-deadlock (`config/order_service.php`) :**
  * La validation d'une commande s'exécute dans `beginTransaction()` / `commit()` / `rollBack()`.
  * `normalize_cart_for_lock()` fusionne les doublons et trie les `product_id` par ordre croissant avant `SELECT ... FOR UPDATE`, limitant les interblocages (`SQLSTATE 40P01`) lors de commandes concurrentes.
  * Les prix et stocks sont systématiquement vérifiés/recalculés côté serveur depuis PostgreSQL.
* **Requêtes optimisées (`files/Orders.php`, `files/Shops-data.php`) :**
  * Chargement des commandes et de leurs articles en **2 requêtes SQL** (suppression du motif N+1).
  * Requêtes catalogue déclenchées explicitement par les pages qui en ont besoin.
* **Authentification & sessions (`config/security.php`, `auth-handler.php`) :**
  * Hachage `PASSWORD_BCRYPT`, régénération d'ID de session (`session_regenerate_id(true)`), cookies `HttpOnly`, `SameSite=Lax`, `session.use_strict_mode=1` et `Secure` auto-détecté en HTTPS.
  * Déconnexion imposée en `POST` avec jeton CSRF (suppression du logout `GET`).
* **CSRF, XSS & Open Redirect :**
  * Jetons aléatoires vérifiés en temps constant via `hash_equals()` sur les formulaires et l'ajout au panier AJAX (`X-CSRF-Token` / `csrf_token`).
  * Échappement HTML systématique via `e()` et validation stricte des redirections internes (`safe_redirect_path()`).
* **Cloisonnement serveur (`.htaccess` & `.dockerignore`) :**
  * Réponse `403 Forbidden` sur `/config`, `/database`, `/tests`, `/.git` et `/.env`, avec `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN` et `Referrer-Policy`.

---

## Démarrage rapide en local (Docker)

```bash
docker compose up --build
```

* **Application :** `http://localhost:8080`
* **Endpoint de santé :** `http://localhost:8080/health.php`
* **PostgreSQL (hôte) :** port `5434` par défaut (modifiable via `POSTGRES_PORT`)

Pour arrêter et supprimer les volumes locaux :

```bash
docker compose down -v
```

---

## Variables d'environnement

| Variable | Exemple | Description |
| :--- | :--- | :--- |
| `DATABASE_URL` | `postgres://etool:etool_dev_password@db:5432/etool?sslmode=disable` | Chaîne de connexion PostgreSQL utilisée par `config/db.php` |
| `PORT` | `8080` | Port d'écoute Apache dans le conteneur |
| `POSTGRES_PORT` | `5434` | Port exposé sur l'hôte par `docker-compose.yml` |
| `APP_PORT` | `8080` | Port HTTP exposé sur l'hôte par `docker-compose.yml` |

---

## Tests automatisés et CI/CD

### Exécution locale des tests

Avec la base PostgreSQL démarrée :

```bash
DATABASE_URL="postgres://etool:etool_dev_password@127.0.0.1:5434/etool?sslmode=disable" php tests/run_tests.php
```

Couverture actuelle :
* Échappement XSS (`e()`), génération/validation CSRF, blocage Open Redirect / CRLF / antislashs.
* Tri déterministe et fusion du panier (`normalize_cart_for_lock()`).
* Présence des 6 tables et idempotence du jeu de données initial.
* Blocage de la contrainte `CHECK` (`SQLSTATE 23514`).
* Création de commande avec recalcul serveur et `rollBack()` complet en cas de rupture de stock.

### Pipeline GitHub Actions (`.github/workflows/ci.yml`)

1. **`quality-and-tests`** : vérifie qu'aucun `.env` n'est suivi par Git, lance `php -l` sur tous les fichiers `.php`, charge `database/schema.sql` deux fois sur PostgreSQL 16 puis exécute `tests/run_tests.php`.
2. **`build-docker`** : construit l'image Docker, démarre PostgreSQL + l'application, vérifie `GET /health.php` (`200`) et confirme le blocage `403` sur `/config/db.php` et `/database/schema.sql`.

---

## Comptes de démonstration

* **Vendeur :** `artisan@etool.cg` / `password`
* **Client :** `client@etool.cg` / `password`

---

## Limites connues et pistes d'évolution

* **Paiement & messagerie :** les modes de paiement sont enregistrés à titre indicatif (pas d'intégration webhook PSP réelle), et les messages de contact sont conservés en session plutôt que dans une table dédiée.
* **Outillage PHP :** ajout possible de Composer (PSR-4), PHPStan et PHPUnit pour formaliser l'analyse statique.
* **Stockage médias :** externalisation des images vers un stockage objet (S3 / R2) pour un déploiement multi-instances sans état local.
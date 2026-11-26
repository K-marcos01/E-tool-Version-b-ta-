# E-tool — Marketplace Artisanale (Validation AT 2)

Application web full-stack de commerce artisanal permettant aux visiteurs d'explorer les boutiques, aux clients de créer un compte sécurisé, de gérer un panier et de passer commande avec suivi et reçu numérique.

## 1. Architecture Technique

| Composant | Technologie | Rôle |
| :--- | :--- | :--- |
| **Back-End** | PHP 8.3 (typage strict) + Apache | Logique métier, contrôle d'accès, gestion des sessions et transactions |
| **Base de données** | PostgreSQL 16 (Neon) | Persistance relationnelle (utilisateurs, boutiques, produits, commandes) |
| **Accès aux données** | PDO (`pdo_pgsql`) | Requêtes préparées natives (`ATTR_EMULATE_PREPARES => false`) |
| **Conteneurisation** | Docker (`php:8.3-apache`) | Déploiement reproductible sur Render |

## 2. Modèle Relationnel (`database/schema.sql`)

* **`users`** : comptes clients et vendeurs (`id`, `name`, `email` unique, `password_hash`, `role` contrôlé par `CHECK`).
* **`categories`** : catégories de produits (`id`, `name`, `slug` unique).
* **`shops`** : boutiques rattachées à un vendeur (`user_id` → `users.id` avec `ON DELETE CASCADE`).
* **`products`** : catalogue produits (`shop_id` → `shops.id`, `category_id` → `categories.id`, contraintes `CHECK` sur `price >= 0` et `stock >= 0`).
* **`orders`** : commandes clients (`order_number` unique, `user_id` → `users.id`, statut, mode de paiement, adresse).
* **`order_items`** : lignes de commande (`order_id` → `orders.id`, `product_id` → `products.id` avec `ON DELETE RESTRICT`).

## 3. Sécurité Back-End Implémentée (Conformité OWASP)

1. **Protection contre les injections SQL :** utilisation exclusive de **PDO** avec requêtes préparées paramétrées (`:email`, `:id`, etc.).
2. **Intégrité des transactions (ACID) :** la validation d'une commande (`files/Orders.php`) utilise `beginTransaction()`, verrouille les lignes produits via `SELECT ... FOR UPDATE`, crée la commande, insère les lignes et décrémente les stocks avant `commit()` (ou `rollBack()` en cas d'erreur).
3. **Authentification & Sessions sécurisées (`config/security.php`) :**
   * Hachage des mots de passe avec `password_hash(..., PASSWORD_BCRYPT)` et vérification via `password_verify()`.
   * Régénération de l'identifiant de session à la connexion (`session_regenerate_id(true)`).
   * Cookies de session configurés avec `HttpOnly`, `SameSite=Lax`, `use_strict_mode=1` et `Secure` automatique en HTTPS.
4. **Protection CSRF, XSS et Open Redirect :**
   * Jeton aléatoire (`random_bytes(32)`) vérifié en temps constant (`hash_equals`) sur tous les formulaires `POST`.
   * Échappement systématique des sorties HTML via `htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`.
   * Validation stricte des URL de redirection (`safe_redirect_path`) bloquant toute redirection vers un domaine tiers.
5. **Cloisonnement serveur (`.htaccess` & variables d'environnement) :** blocage HTTP `403` sur `/config` et `/database`, et injection des secrets uniquement via `DATABASE_URL`.

## 4. Comptes de Démonstration

* **Compte Vendeur :** `artisan@etool.cg` / `password`
* **Compte Client :** `client@etool.cg` / `password`
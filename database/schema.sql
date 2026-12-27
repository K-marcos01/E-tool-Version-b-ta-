-- Tables : users, categories, shops, products, orders, order_items

CREATE TABLE IF NOT EXISTS users (
    id            SERIAL PRIMARY KEY,
    name          VARCHAR(120) NOT NULL,
    email         VARCHAR(180) NOT NULL UNIQUE,
    phone         VARCHAR(30)  NULL,
    password_hash VARCHAR(255) NOT NULL,
    role          VARCHAR(20)  NOT NULL DEFAULT 'client'
                  CHECK (role IN ('client', 'vendor', 'admin')),
    bio           TEXT         NULL,
    avatar        VARCHAR(500) NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS categories (
    id         SERIAL PRIMARY KEY,
    name       VARCHAR(100) NOT NULL,
    slug       VARCHAR(100) NOT NULL UNIQUE,
    icon       VARCHAR(100) NULL,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS shops (
    id           SERIAL PRIMARY KEY,
    user_id      INT           NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name         VARCHAR(150)  NOT NULL,
    description  TEXT          NULL,
    location     VARCHAR(200)  NULL,
    banner_image VARCHAR(500)  NULL,
    avatar_image VARCHAR(500)  NULL,
    rating       NUMERIC(3,2)  NOT NULL DEFAULT 0.00 CHECK (rating >= 0 AND rating <= 5),
    is_open      BOOLEAN       NOT NULL DEFAULT TRUE,
    is_active    BOOLEAN       NOT NULL DEFAULT TRUE,
    created_at   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_shops_user_id   ON shops(user_id);
CREATE INDEX IF NOT EXISTS idx_shops_is_active ON shops(is_active);

CREATE TABLE IF NOT EXISTS products (
    id          SERIAL PRIMARY KEY,
    shop_id     INT            NOT NULL REFERENCES shops(id) ON DELETE CASCADE,
    category_id INT            NULL REFERENCES categories(id) ON DELETE SET NULL,
    name        VARCHAR(200)   NOT NULL,
    description TEXT           NULL,
    price       NUMERIC(10,2)  NOT NULL CHECK (price >= 0),
    old_price   NUMERIC(10,2)  NULL CHECK (old_price IS NULL OR old_price >= 0),
    image       VARCHAR(500)   NULL,
    stock       INT            NOT NULL DEFAULT 0 CHECK (stock >= 0),
    rating      NUMERIC(3,2)   NOT NULL DEFAULT 0.00 CHECK (rating >= 0 AND rating <= 5),
    is_new      BOOLEAN        NOT NULL DEFAULT FALSE,
    is_active   BOOLEAN        NOT NULL DEFAULT TRUE,
    created_at  TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_products_shop_id     ON products(shop_id);
CREATE INDEX IF NOT EXISTS idx_products_category_id ON products(category_id);
CREATE INDEX IF NOT EXISTS idx_products_is_active   ON products(is_active);

CREATE TABLE IF NOT EXISTS orders (
    id               SERIAL PRIMARY KEY,
    order_number     VARCHAR(40)   NOT NULL UNIQUE,
    user_id          INT           NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    total_amount     NUMERIC(10,2) NOT NULL CHECK (total_amount >= 0),
    shipping_fee     NUMERIC(10,2) NOT NULL DEFAULT 2500.00 CHECK (shipping_fee >= 0),
    status           VARCHAR(20)   NOT NULL DEFAULT 'confirmed'
                     CHECK (status IN ('pending', 'confirmed', 'processing', 'shipped', 'delivered', 'cancelled')),
    payment_method   VARCHAR(50)   NOT NULL DEFAULT 'Mobile Money',
    shipping_address TEXT          NOT NULL,
    note             TEXT          NULL,
    created_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_orders_user_id ON orders(user_id);

CREATE TABLE IF NOT EXISTS order_items (
    id         SERIAL PRIMARY KEY,
    order_id   INT           NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    product_id INT           NOT NULL REFERENCES products(id) ON DELETE RESTRICT,
    quantity   INT           NOT NULL CHECK (quantity > 0),
    unit_price NUMERIC(10,2) NOT NULL CHECK (unit_price >= 0)
);

CREATE INDEX IF NOT EXISTS idx_order_items_order_id   ON order_items(order_id);
CREATE INDEX IF NOT EXISTS idx_order_items_product_id ON order_items(product_id);

-- Données initiales (mot de passe des comptes démo : password)
INSERT INTO users (id, name, email, phone, password_hash, role, bio)
VALUES
    (1, 'Aurélie Makosso', 'artisan@etool.cg', '+242 06 600 11 22',
     '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'vendor',
     'Créatrice d''objets artisanaux en céramique et textile naturel à Pointe-Noire.'),
    (2, 'Marc Ndinga', 'client@etool.cg', '+242 06 700 33 44',
     '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'client',
     NULL)
ON CONFLICT DO NOTHING;

SELECT setval(pg_get_serial_sequence('users', 'id'), (SELECT COALESCE(MAX(id), 1) FROM users));

INSERT INTO categories (id, name, slug) VALUES
    (1, 'Décoration',   'decoration'),
    (2, 'Vêtements',    'vetements'),
    (3, 'Bijoux',       'bijoux'),
    (4, 'Épicerie',     'epicerie'),
    (5, 'Céramique',    'ceramique'),
    (6, 'Maroquinerie', 'maroquinerie')
ON CONFLICT DO NOTHING;

SELECT setval(pg_get_serial_sequence('categories', 'id'), (SELECT COALESCE(MAX(id), 1) FROM categories));

INSERT INTO shops (id, user_id, name, description, location, banner_image, avatar_image, rating, is_open, is_active)
VALUES
    (1, 1, 'Maison & Sens',
     'Boutique spécialisée dans la décoration d''intérieur artisanale. Chaque pièce est fabriquée à la main avec des matériaux naturels et durables.',
     'Pointe-Noire, Congo', '../Img/HOME.jpeg', '../Img/Deco%201.jpeg', 4.80, TRUE, TRUE),
    (2, 1, 'Atelier du Fil',
     'Créations textiles uniques : vêtements, accessoires et linge de maison tissés à la main par des artisans locaux certifiés.',
     'Brazzaville, Congo', '../Img/Tissu.jpeg', '../Img/Style%20A.jpeg', 4.70, TRUE, TRUE)
ON CONFLICT (id) DO NOTHING;

SELECT setval(pg_get_serial_sequence('shops', 'id'), (SELECT COALESCE(MAX(id), 1) FROM shops));

INSERT INTO products (id, shop_id, category_id, name, description, price, old_price, image, stock, rating, is_new, is_active)
VALUES
    (1,  1, 1, 'Vase en terre cuite',        'Vase fait main en terre cuite naturelle, finition mate. Hauteur 28 cm.',        18500, NULL,  '../Img/Deco%201.jpeg',       12, 4.8, TRUE,  TRUE),
    (2,  1, 5, 'Bol céramique artisanal',     'Bol en grès émaillé, disponible en 3 coloris. Passe au lave-vaisselle.',       12500, 16000, '../Img/Deco%202.jpeg',        8, 4.6, FALSE, TRUE),
    (3,  1, 1, 'Photophore en verre soufflé', 'Photophore artisanal en verre soufflé à la bouche. Teintes irisées uniques.',  24000, NULL,  '../Img/Deco%204.jpeg',        5, 4.9, FALSE, TRUE),
    (4,  1, 1, 'Plateau en bois flotté',      'Plateau décoratif en bois flotté, traitement naturel. Pièce unique.',         32000, NULL,  '../Img/Clock.jpeg',           3, 5.0, TRUE,  TRUE),
    (5,  1, 5, 'Set de 4 tasses en grès',     'Tasses en grès artisanal, oreille ergonomique. Idéal pour le thé et le café.', 23500, 28000, '../Img/Divers.jpeg',         15, 4.7, FALSE, TRUE),
    (6,  1, 1, 'Bougie parfumée naturelle',   'Bougie 100% cire de soja, parfum bois de cèdre & vanille. 40h de combustion.', 11000, NULL,  '../Img/Index.jpeg',          20, 4.5, TRUE,  TRUE),
    (7,  2, 2, 'Écharpe tissée à la main',    'Écharpe en laine mérinos, motifs géométriques. 180 × 30 cm.',                 42000, NULL,  '../Img/Tissu.jpeg',           7, 4.9, TRUE,  TRUE),
    (8,  2, 3, 'Bracelet macramé',            'Bracelet réglable en fil de coton ciré, fermoir en laiton doré.',               9500, NULL,  '../Img/Accessorize.jpeg',    30, 4.4, FALSE, TRUE),
    (9,  2, 2, 'Sac fourre-tout en lin',      'Sac en lin naturel, poignées en corde tressée. Lavable en machine.',          22500, 29000, '../Img/Bag_home.jpeg',        9, 4.7, FALSE, TRUE),
    (10, 2, 6, 'Pochette en cuir végétal',    'Pochette A5 en cuir végétal tanné. Fermeture pression.',                       36000, NULL,  '../Img/Sac%20Louis.jpeg',     4, 4.8, TRUE,  TRUE),
    (11, 2, 2, 'Pull en alpaga',              'Pull oversize en alpaga, col rond. Disponible en M/L/XL.',                   65000, 75000, '../Img/Pull.jpeg',            6, 4.6, FALSE, TRUE),
    (12, 2, 3, 'Collier céramique & fil',     'Collier pendentif en céramique peint à la main, fil de soie. Pièce unique.',   17500, NULL,  '../Img/Cadeau%20amical.jpeg', 2, 5.0, TRUE,  TRUE)
ON CONFLICT (id) DO NOTHING;

SELECT setval(pg_get_serial_sequence('products', 'id'), (SELECT COALESCE(MAX(id), 1) FROM products));
CREATE TABLE roles (
    id integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    name text NOT NULL UNIQUE,
    permissions jsonb NOT NULL DEFAULT '[]',
    is_admin boolean NOT NULL DEFAULT false
);

INSERT INTO roles (name, permissions, is_admin) VALUES
    ('Administrador', '[]', true),
    ('Operaciones', '["catalogs","inventory","evidence","reports"]', false),
    ('Consulta', '["reports"]', false);

CREATE TABLE users (
    id integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    role_id integer NOT NULL REFERENCES roles,
    name text NOT NULL,
    email text NOT NULL UNIQUE CHECK (email = lower(email)),
    password_hash text NOT NULL,
    active boolean NOT NULL DEFAULT true,
    session_version integer NOT NULL DEFAULT 0
);

CREATE TABLE password_tokens (
    token_hash char(64) PRIMARY KEY,
    user_id integer NOT NULL REFERENCES users ON DELETE CASCADE,
    created_at timestamptz NOT NULL DEFAULT now(),
    expires_at timestamptz NOT NULL
);

CREATE INDEX password_tokens_user ON password_tokens (user_id);

CREATE TABLE auth_attempts (
    scope text NOT NULL,
    key_hash char(64) NOT NULL,
    attempts integer NOT NULL DEFAULT 1,
    expires_at timestamptz NOT NULL,
    PRIMARY KEY (scope, key_hash)
);

CREATE TABLE categories (
    id integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    name text NOT NULL UNIQUE,
    active boolean NOT NULL DEFAULT true
);

CREATE TABLE warehouses (
    id integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    name text NOT NULL UNIQUE,
    active boolean NOT NULL DEFAULT true
);

CREATE TABLE products (
    id integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    sku text NOT NULL UNIQUE,
    name text NOT NULL,
    category_id integer NOT NULL REFERENCES categories,
    active boolean NOT NULL DEFAULT true
);

CREATE TABLE stock (
    product_id integer NOT NULL REFERENCES products,
    warehouse_id integer NOT NULL REFERENCES warehouses,
    quantity bigint NOT NULL DEFAULT 0 CHECK (quantity >= 0),
    PRIMARY KEY (product_id, warehouse_id)
);

CREATE TABLE movements (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    type text NOT NULL CHECK (type IN ('entrada', 'salida', 'transferencia')),
    origin_id integer REFERENCES warehouses,
    destination_id integer REFERENCES warehouses,
    user_id integer REFERENCES users ON DELETE SET NULL,
    request_key uuid NOT NULL UNIQUE,
    request_hash char(64) NOT NULL,
    operator text NOT NULL,
    note text NOT NULL DEFAULT '',
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK (
        (type = 'entrada' AND origin_id IS NULL AND destination_id IS NOT NULL)
        OR (type = 'salida' AND origin_id IS NOT NULL AND destination_id IS NULL)
        OR (type = 'transferencia' AND origin_id IS NOT NULL AND destination_id IS NOT NULL AND origin_id <> destination_id)
    )
);

CREATE TABLE movement_items (
    movement_id bigint NOT NULL REFERENCES movements,
    product_id integer NOT NULL REFERENCES products,
    quantity integer NOT NULL CHECK (quantity > 0),
    PRIMARY KEY (movement_id, product_id)
);

CREATE INDEX movements_date ON movements (created_at DESC, id DESC);
CREATE INDEX movement_items_product ON movement_items (product_id);

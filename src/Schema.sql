-- Hive Database Schema
-- PostgreSQL 17 — Oklahoma Cannabis POS
-- Designed for OMMA compliance + Metrc integration

-- Enable UUID extension
CREATE EXTENSION IF NOT EXISTS "uuid-ossp";
CREATE EXTENSION IF NOT EXISTS "pgcrypto";

-- ============================================================
-- CORE TABLES
-- ============================================================

-- Dispensaries (our customers — each is a licensed OK dispensary)
CREATE TABLE company (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(255) NOT NULL,
    license_number VARCHAR(50) UNIQUE NOT NULL,  -- OMMA license #
    address_line1 VARCHAR(255),
    address_line2 VARCHAR(255),
    city VARCHAR(100),
    state VARCHAR(2) DEFAULT 'OK',
    zip VARCHAR(10),
    phone VARCHAR(20),
    email VARCHAR(255),
    tier VARCHAR(20) DEFAULT 'seed' CHECK (tier IN ('seed', 'grove', 'canopy')),
    stripe_customer_id VARCHAR(255),
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- Users (employees who log into the POS)
CREATE TABLE "user" (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    email VARCHAR(255) UNIQUE NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    display_name VARCHAR(100) NOT NULL,
    role VARCHAR(20) DEFAULT 'staff' CHECK (role IN ('owner', 'manager', 'staff', 'admin')),
    pin_code VARCHAR(10),  -- Quick PIN for POS terminal
    is_active BOOLEAN DEFAULT true,
    last_login_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- Patients (dispensary customers — OMMA card holders)
CREATE TABLE contact (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    email VARCHAR(255),
    phone VARCHAR(20),
    date_of_birth DATE NOT NULL,
    omma_card_number VARCHAR(50),  -- OMMA patient card #
    omma_card_expires DATE,
    state VARCHAR(2) DEFAULT 'OK',
    address_line1 VARCHAR(255),
    city VARCHAR(100),
    zip VARCHAR(10),
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- Product Categories
CREATE TABLE product_type (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    name VARCHAR(100) NOT NULL,  -- Flower, Concentrate, Edible, Topical, etc.
    sort_order INT DEFAULT 0,
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- Products
CREATE TABLE product (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    product_type_id UUID REFERENCES product_type(id),
    name VARCHAR(255) NOT NULL,
    description TEXT,  -- OMMA-compliant (no health claims)
    sku VARCHAR(100),
    barcode VARCHAR(100),
    -- Cannabis-specific fields
    thc_percent DECIMAL(5,2),
    cbd_percent DECIMAL(5,2),
    weight_grams DECIMAL(8,3),
    terpene_profile JSONB,  -- {myrcene: 0.5, limonene: 0.3, ...}
    -- Pricing
    price_unit DECIMAL(10,2) NOT NULL,  -- price per unit
    price_gram DECIMAL(10,2),           -- price per gram (flower)
    tax_rate DECIMAL(5,4) DEFAULT 0.0000,
    -- Inventory
    quantity_on_hand DECIMAL(10,3) DEFAULT 0,
    quantity_threshold DECIMAL(10,3) DEFAULT 0,  -- low stock alert
    -- Metrc
    metrc_package_id VARCHAR(100),  -- Metrc package tag
    metrc_lab_test_id VARCHAR(100),
    -- Catalog
    is_visible BOOLEAN DEFAULT true,  -- show in public catalog
    image_url VARCHAR(500),
    -- Status
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- Inventory Transactions (every change tracked)
CREATE TABLE inventory_log (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    product_id UUID NOT NULL REFERENCES product(id),
    user_id UUID REFERENCES "user(id"),
    type VARCHAR(20) NOT NULL CHECK (type IN ('receive', 'adjust', 'sale', 'return', 'waste', 'transfer')),
    quantity_before DECIMAL(10,3) NOT NULL,
    quantity_change DECIMAL(10,3) NOT NULL,  -- positive = add, negative = remove
    quantity_after DECIMAL(10,3) NOT NULL,
    reason VARCHAR(255),
    metrc_id VARCHAR(100),  -- Metrc sync reference
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- Sales / Transactions
CREATE TABLE "transaction" (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    user_id UUID REFERENCES "user(id"),
    contact_id UUID REFERENCES contact(id),  -- patient who purchased
    -- Transaction info
    type VARCHAR(20) DEFAULT 'sale' CHECK (type IN ('sale', 'refund', 'void')),
    status VARCHAR(20) DEFAULT 'completed' CHECK (status IN ('pending', 'completed', 'voided', 'refunded')),
    receipt_number VARCHAR(50) UNIQUE NOT NULL,
    -- Totals
    subtotal DECIMAL(10,2) NOT NULL DEFAULT 0,
    tax_total DECIMAL(10,2) NOT NULL DEFAULT 0,
    discount_total DECIMAL(10,2) NOT NULL DEFAULT 0,
    total DECIMAL(10,2) NOT NULL DEFAULT 0,
    -- Payment
    payment_type VARCHAR(20) CHECK (payment_type IN ('cash', 'card', 'ach', 'other')),
    stripe_payment_id VARCHAR(255),
    -- Compliance
    omma_disclosure_printed BOOLEAN DEFAULT false,  -- "OMMA patients 18+"
    patient_age_verified BOOLEAN DEFAULT false,
    purchase_limit_checked BOOLEAN DEFAULT false,
    -- Metrc
    metrc_sales_id VARCHAR(100),
    -- Timestamps
    completed_at TIMESTAMP WITH TIME ZONE,
    voided_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- Transaction Line Items (each product in a sale)
CREATE TABLE transaction_item (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    transaction_id UUID NOT NULL REFERENCES "transaction"(id) ON DELETE CASCADE,
    product_id UUID NOT NULL REFERENCES product(id),
    quantity DECIMAL(10,3) NOT NULL,
    price_unit DECIMAL(10,2) NOT NULL,
    tax_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    total DECIMAL(10,2) NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- Compliance Audit Log (immutable — every compliance-related action)
CREATE TABLE audit_log (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    user_id UUID REFERENCES "user(id"),
    action VARCHAR(50) NOT NULL,  -- login, sale, void, inventory_adjust, patient_verify, etc.
    entity_type VARCHAR(50),       -- transaction, product, contact, etc.
    entity_id UUID,
    details JSONB,                 -- {ip: "...", patient_omma: "...", amount: ...}
    ip_address VARCHAR(45),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- Purchase Limit Tracking (daily/monthly per patient)
CREATE TABLE purchase_tracking (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    contact_id UUID NOT NULL REFERENCES contact(id),
    period_type VARCHAR(10) NOT NULL CHECK (period_type IN ('daily', 'monthly')),
    period_date DATE NOT NULL,
    flower_grams DECIMAL(10,3) DEFAULT 0,
    concentrate_grams DECIMAL(10,3) DEFAULT 0,
    edible_mg INT DEFAULT 0,  -- total THC mg
    UNIQUE(company_id, contact_id, period_type, period_date)
);

-- API Keys (for Metrc, webhooks, etc.)
CREATE TABLE api_key (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    name VARCHAR(100) NOT NULL,  -- "Metrc", "Webhook", etc.
    key_hash VARCHAR(255) NOT NULL,
    scopes JSONB DEFAULT '[]',
    expires_at TIMESTAMP WITH TIME ZONE,
    last_used_at TIMESTAMP WITH TIME ZONE,
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- Sessions
CREATE TABLE session_store (
    id VARCHAR(128) PRIMARY KEY,
    data BYTEA NOT NULL,
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- ============================================================
-- INDEXES
-- ============================================================
CREATE INDEX idx_product_company ON product(company_id);
CREATE INDEX idx_product_type ON product(product_type_id);
CREATE INDEX idx_product_active ON product(company_id, is_active);
CREATE INDEX idx_product_sku ON product(sku);
CREATE INDEX idx_inventory_log_product ON inventory_log(product_id);
CREATE INDEX idx_inventory_log_created ON inventory_log(created_at);
CREATE INDEX idx_transaction_company ON "transaction"(company_id);
CREATE INDEX idx_transaction_created ON "transaction"(created_at);
CREATE INDEX idx_transaction_contact ON "transaction"(contact_id);
CREATE INDEX idx_transaction_receipt ON "transaction"(receipt_number);
CREATE INDEX idx_audit_log_company ON audit_log(company_id);
CREATE INDEX idx_audit_log_created ON audit_log(created_at);
CREATE INDEX idx_purchase_tracking_contact ON purchase_tracking(contact_id, period_date);
CREATE INDEX idx_contact_omma ON contact(omma_card_number);
CREATE INDEX idx_contact_company ON contact(company_id);

-- ============================================================
-- FUNCTIONS
-- ============================================================

-- Auto-update updated_at timestamp
CREATE OR REPLACE FUNCTION update_updated_at()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

-- Apply to all tables with updated_at
CREATE TRIGGER company_updated_at BEFORE UPDATE ON company FOR EACH ROW EXECUTE FUNCTION update_updated_at();
CREATE TRIGGER user_updated_at BEFORE UPDATE ON "user" FOR EACH ROW EXECUTE FUNCTION update_updated_at();
CREATE TRIGGER contact_updated_at BEFORE UPDATE ON contact FOR EACH ROW EXECUTE FUNCTION update_updated_at();
CREATE TRIGGER product_updated_at BEFORE UPDATE ON product FOR EACH ROW EXECUTE FUNCTION update_updated_at();
CREATE TRIGGER transaction_updated_at BEFORE UPDATE ON "transaction" FOR EACH ROW EXECUTE FUNCTION update_updated_at();

-- Generate receipt number: RCP-YYYYMMDD-XXXX
CREATE OR REPLACE FUNCTION generate_receipt_number()
RETURNS VARCHAR(50) AS $$
DECLARE
    seq_part VARCHAR(4);
    date_part VARCHAR(8);
BEGIN
    date_part = TO_CHAR(NOW(), 'YYYYMMDD');
    seq_part = LPAD(NEXTVAL('receipt_seq')::TEXT, 4, '0');
    RETURN 'RCP-' || date_part || '-' || seq_part;
END;
$$ LANGUAGE plpgsql;

CREATE SEQUENCE IF NOT EXISTS receipt_seq START 1;

-- ── AUTH: Invitations + OAuth ──

-- Add auth_provider column to users if not exists
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='user' AND column_name='auth_provider') THEN
        ALTER TABLE "user" ADD COLUMN auth_provider VARCHAR(20) DEFAULT 'email';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='user' AND column_name='avatar_url') THEN
        ALTER TABLE "user" ADD COLUMN avatar_url VARCHAR(500);
    END IF;
END$$;

-- Invitations table
CREATE TABLE IF NOT EXISTS user_invitation (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    email VARCHAR(255) NOT NULL,
    role VARCHAR(20) DEFAULT 'staff',
    invited_by UUID REFERENCES "user"(id),
    token VARCHAR(128) UNIQUE NOT NULL,
    status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending', 'accepted', 'expired', 'revoked')),
    sent_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    accepted_at TIMESTAMP WITH TIME ZONE,
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_invitation_email ON user_invitation(email);
CREATE INDEX IF NOT EXISTS idx_invitation_company ON user_invitation(company_id);
CREATE INDEX IF NOT EXISTS idx_invitation_token ON user_invitation(token);

-- ── MULTI-LOCATION SUPPORT ──

-- Add location support
CREATE TABLE IF NOT EXISTS location (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    name VARCHAR(255) NOT NULL,
    address_line1 VARCHAR(255),
    address_line2 VARCHAR(255),
    city VARCHAR(100),
    state VARCHAR(2) DEFAULT 'OK',
    zip VARCHAR(10),
    phone VARCHAR(20),
    is_primary BOOLEAN DEFAULT false,
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_location_company ON location(company_id);

-- Add location_id to transactions
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='transaction' AND column_name='location_id') THEN
        ALTER TABLE "transaction" ADD COLUMN location_id UUID REFERENCES location(id);
    END IF;
END$$;

-- Add location_id to inventory
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='product' AND column_name='location_id') THEN
        ALTER TABLE product ADD COLUMN location_id UUID REFERENCES location(id);
    END IF;
END$$;

-- Inventory transfers between locations
CREATE TABLE IF NOT EXISTS inventory_transfer (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    from_location_id UUID NOT NULL REFERENCES location(id),
    to_location_id UUID NOT NULL REFERENCES location(id),
    product_id UUID NOT NULL REFERENCES product(id),
    quantity DECIMAL(10,3) NOT NULL,
    status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending', 'in_transit', 'completed', 'cancelled')),
    requested_by UUID REFERENCES "user"(id),
    approved_by UUID REFERENCES "user"(id),
    completed_at TIMESTAMP WITH TIME ZONE,
    notes TEXT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_transfer_company ON inventory_transfer(company_id);
CREATE INDEX IF NOT EXISTS idx_transfer_status ON inventory_transfer(status);

-- ── SUBSCRIPTION BILLING ──

CREATE TABLE IF NOT EXISTS subscription_invoice (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    stripe_invoice_id VARCHAR(255) UNIQUE,
    amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending', 'paid', 'failed', 'void')),
    period_start TIMESTAMP WITH TIME ZONE,
    period_end TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_sub_invoice_company ON subscription_invoice(company_id);

-- Notifications
CREATE TABLE IF NOT EXISTS notification (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    user_id UUID REFERENCES "user"(id),
    type VARCHAR(50) NOT NULL,
    title VARCHAR(255) NOT NULL,
    message TEXT,
    is_read BOOLEAN DEFAULT false,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_notification_company ON notification(company_id, is_read);

-- Add subscription fields to company
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='company' AND column_name='stripe_customer_id') THEN
        ALTER TABLE company ADD COLUMN stripe_customer_id VARCHAR(255);
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='company' AND column_name='stripe_subscription_id') THEN
        ALTER TABLE company ADD COLUMN stripe_subscription_id VARCHAR(255);
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='company' AND column_name='subscription_status') THEN
        ALTER TABLE company ADD COLUMN subscription_status VARCHAR(20) DEFAULT 'inactive';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='company' AND column_name='subscription_period_start') THEN
        ALTER TABLE company ADD COLUMN subscription_period_start TIMESTAMP WITH TIME ZONE;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='company' AND column_name='subscription_period_end') THEN
        ALTER TABLE company ADD COLUMN subscription_period_end TIMESTAMP WITH TIME ZONE;
    END IF;
END$$;

-- Hive POS Database Schema
-- PostgreSQL 17 — Alternative Retail Point of Sale
-- Supports: dispensaries, vape shops, kratom bars, smoke shops

CREATE EXTENSION IF NOT EXISTS "uuid-ossp";
CREATE EXTENSION IF NOT EXISTS "pgcrypto";

-- ═══ CORE TABLES ═══

CREATE TABLE company (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name VARCHAR(255) NOT NULL,
    license_number VARCHAR(50) UNIQUE NOT NULL,
    address_line1 VARCHAR(255), address_line2 VARCHAR(255),
    city VARCHAR(100), state VARCHAR(2) DEFAULT 'OK', zip VARCHAR(10),
    phone VARCHAR(20), email VARCHAR(255),
    tier VARCHAR(20) DEFAULT 'seed' CHECK (tier IN ('seed','grove','hive')),
    stripe_customer_id VARCHAR(255), stripe_subscription_id VARCHAR(255),
    subscription_status VARCHAR(20) DEFAULT 'inactive',
    subscription_period_start TIMESTAMP WITH TIME ZONE,
    subscription_period_end TIMESTAMP WITH TIME ZONE,
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE TABLE "user" (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    email VARCHAR(255) UNIQUE NOT NULL, password_hash VARCHAR(255) NOT NULL,
    display_name VARCHAR(100) NOT NULL, role VARCHAR(20) DEFAULT 'staff' CHECK (role IN ('owner','manager','staff','admin')),
    pin_code VARCHAR(10), auth_provider VARCHAR(20) DEFAULT 'email', avatar_url VARCHAR(500),
    is_active BOOLEAN DEFAULT true, last_login_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(), updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE TABLE contact (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    first_name VARCHAR(100) NOT NULL, last_name VARCHAR(100) NOT NULL,
    email VARCHAR(255), phone VARCHAR(20), date_of_birth DATE NOT NULL,
    omma_card_number VARCHAR(50), omma_card_expires DATE,
    state VARCHAR(2) DEFAULT 'OK', address_line1 VARCHAR(255), city VARCHAR(100), zip VARCHAR(10),
    loyalty_points INT DEFAULT 0, loyalty_tier VARCHAR(20) DEFAULT 'bronze',
    lifetime_spend DECIMAL(10,2) DEFAULT 0, visit_count INT DEFAULT 0,
    is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(), updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE TABLE product_type (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    name VARCHAR(100) NOT NULL, sort_order INT DEFAULT 0, is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE TABLE product (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    product_type_id UUID REFERENCES product_type(id),
    location_id UUID, -- set after location table created
    name VARCHAR(255) NOT NULL, description TEXT, sku VARCHAR(100), barcode VARCHAR(100),
    thc_percent DECIMAL(5,2), cbd_percent DECIMAL(5,2), weight_grams DECIMAL(8,3),
    terpene_profile JSONB, price_unit DECIMAL(10,2) NOT NULL, price_gram DECIMAL(10,2),
    tax_rate DECIMAL(5,4) DEFAULT 0.0000,
    quantity_on_hand DECIMAL(10,3) DEFAULT 0, quantity_threshold DECIMAL(10,3) DEFAULT 0,
    metrc_package_id VARCHAR(100), metrc_lab_test_id VARCHAR(100),
    is_visible BOOLEAN DEFAULT true, image_url VARCHAR(500), is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(), updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE TABLE inventory_log (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    product_id UUID NOT NULL REFERENCES product(id),
    user_id UUID REFERENCES "user"(id),
    type VARCHAR(20) NOT NULL CHECK (type IN ('receive','adjust','sale','return','waste','transfer')),
    quantity_before DECIMAL(10,3) NOT NULL, quantity_change DECIMAL(10,3) NOT NULL,
    quantity_after DECIMAL(10,3) NOT NULL, reason VARCHAR(255), metrc_id VARCHAR(100),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE TABLE "transaction" (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    user_id UUID REFERENCES "user"(id), contact_id UUID REFERENCES contact(id),
    location_id UUID, -- set after location table created
    type VARCHAR(20) DEFAULT 'sale' CHECK (type IN ('sale','refund','void')),
    status VARCHAR(20) DEFAULT 'completed' CHECK (status IN ('pending','completed','voided','refunded')),
    receipt_number VARCHAR(50) UNIQUE NOT NULL,
    subtotal DECIMAL(10,2) DEFAULT 0, tax_total DECIMAL(10,2) DEFAULT 0,
    discount_total DECIMAL(10,2) DEFAULT 0, total DECIMAL(10,2) DEFAULT 0,
    payment_type VARCHAR(20) CHECK (payment_type IN ('cash','card','ach','other')),
    stripe_payment_id VARCHAR(255),
    omma_disclosure_printed BOOLEAN DEFAULT false,
    patient_age_verified BOOLEAN DEFAULT false, purchase_limit_checked BOOLEAN DEFAULT false,
    metrc_sales_id VARCHAR(100),
    completed_at TIMESTAMP WITH TIME ZONE, voided_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(), updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE TABLE transaction_item (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    transaction_id UUID NOT NULL REFERENCES "transaction"(id) ON DELETE CASCADE,
    product_id UUID NOT NULL REFERENCES product(id),
    quantity DECIMAL(10,3) NOT NULL, price_unit DECIMAL(10,2) NOT NULL,
    tax_amount DECIMAL(10,2) DEFAULT 0, discount_amount DECIMAL(10,2) DEFAULT 0,
    total DECIMAL(10,2) NOT NULL, created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE TABLE audit_log (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    user_id UUID REFERENCES "user"(id), action VARCHAR(50) NOT NULL,
    entity_type VARCHAR(50), entity_id UUID, details JSONB, ip_address VARCHAR(45),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE TABLE purchase_tracking (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    contact_id UUID NOT NULL REFERENCES contact(id),
    period_type VARCHAR(10) NOT NULL CHECK (period_type IN ('daily','monthly')),
    period_date DATE NOT NULL, flower_grams DECIMAL(10,3) DEFAULT 0,
    concentrate_grams DECIMAL(10,3) DEFAULT 0, edible_mg INT DEFAULT 0,
    UNIQUE(company_id, contact_id, period_type, period_date)
);

CREATE TABLE api_key (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    name VARCHAR(100) NOT NULL, key_hash VARCHAR(255) NOT NULL,
    scopes JSONB DEFAULT '[]', expires_at TIMESTAMP WITH TIME ZONE,
    last_used_at TIMESTAMP WITH TIME ZONE, is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE TABLE session_store (
    id VARCHAR(128) PRIMARY KEY, data BYTEA NOT NULL,
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL, created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- ═══ AUTH: Invitations ═══

CREATE TABLE user_invitation (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    email VARCHAR(255) NOT NULL, role VARCHAR(20) DEFAULT 'staff',
    invited_by UUID REFERENCES "user"(id), token VARCHAR(128) UNIQUE NOT NULL,
    status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending','accepted','expired','revoked')),
    sent_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(), accepted_at TIMESTAMP WITH TIME ZONE,
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL, created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- ═══ MULTI-LOCATION ═══

CREATE TABLE location (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    name VARCHAR(255) NOT NULL, address_line1 VARCHAR(255), address_line2 VARCHAR(255),
    city VARCHAR(100), state VARCHAR(2) DEFAULT 'OK', zip VARCHAR(10), phone VARCHAR(20),
    is_primary BOOLEAN DEFAULT false, is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- Add FK from product/location
ALTER TABLE product ADD CONSTRAINT fk_product_location FOREIGN KEY (location_id) REFERENCES location(id);

CREATE TABLE inventory_transfer (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    from_location_id UUID NOT NULL REFERENCES location(id),
    to_location_id UUID NOT NULL REFERENCES location(id),
    product_id UUID NOT NULL REFERENCES product(id),
    quantity DECIMAL(10,3) NOT NULL,
    status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending','in_transit','completed','cancelled')),
    requested_by UUID REFERENCES "user"(id), approved_by UUID REFERENCES "user"(id),
    completed_at TIMESTAMP WITH TIME ZONE, notes TEXT, created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- ═══ SUBSCRIPTION BILLING ═══

CREATE TABLE subscription_invoice (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    stripe_invoice_id VARCHAR(255) UNIQUE, amount DECIMAL(10,2) DEFAULT 0,
    status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending','paid','failed','void')),
    period_start TIMESTAMP WITH TIME ZONE, period_end TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE TABLE notification (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    user_id UUID REFERENCES "user"(id), type VARCHAR(50) NOT NULL,
    title VARCHAR(255) NOT NULL, message TEXT, is_read BOOLEAN DEFAULT false,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- ═══ LOYALTY PROGRAM ═══

CREATE TABLE loyalty_log (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    contact_id UUID NOT NULL REFERENCES contact(id) ON DELETE CASCADE,
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    points INT NOT NULL, reason VARCHAR(255), created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE TABLE loyalty_reward (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    name VARCHAR(255) NOT NULL, description TEXT, points_cost INT DEFAULT 0,
    discount_type VARCHAR(20) DEFAULT 'percent' CHECK (discount_type IN ('percent','fixed','free_item')),
    discount_value DECIMAL(10,2) DEFAULT 0, is_active BOOLEAN DEFAULT true,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE TABLE loyalty_redemption (
    id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    contact_id UUID NOT NULL REFERENCES contact(id) ON DELETE CASCADE,
    company_id UUID NOT NULL REFERENCES company(id) ON DELETE CASCADE,
    reward_id UUID NOT NULL REFERENCES loyalty_reward(id),
    points_cost INT NOT NULL, created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

-- ═══ INDEXES ═══

CREATE INDEX idx_product_company ON product(company_id);
CREATE INDEX idx_product_type ON product(product_type_id);
CREATE INDEX idx_product_active ON product(company_id, is_active);
CREATE INDEX idx_product_sku ON product(sku);
CREATE INDEX idx_inv_product ON inventory_log(product_id);
CREATE INDEX idx_txn_company ON "transaction"(company_id);
CREATE INDEX idx_txn_created ON "transaction"(created_at);
CREATE INDEX idx_txn_contact ON "transaction"(contact_id);
CREATE INDEX idx_txn_receipt ON "transaction"(receipt_number);
CREATE INDEX idx_audit_company ON audit_log(company_id);
CREATE INDEX idx_pt_contact ON purchase_tracking(contact_id, period_date);
CREATE INDEX idx_contact_company ON contact(company_id);
CREATE INDEX idx_invitation_email ON user_invitation(email);
CREATE INDEX idx_invitation_company ON user_invitation(company_id);
CREATE INDEX idx_location_company ON location(company_id);
CREATE INDEX idx_transfer_company ON inventory_transfer(company_id);
CREATE INDEX idx_sub_invoice_company ON subscription_invoice(company_id);
CREATE INDEX idx_notification_company ON notification(company_id, is_read);
CREATE INDEX idx_loyalty_log_contact ON loyalty_log(contact_id);
CREATE INDEX idx_loyalty_reward_company ON loyalty_reward(company_id);

-- ═══ FUNCTIONS ═══

CREATE OR REPLACE FUNCTION update_updated_at()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER company_updated_at BEFORE UPDATE ON company FOR EACH ROW EXECUTE FUNCTION update_updated_at();
CREATE TRIGGER user_updated_at BEFORE UPDATE ON "user" FOR EACH ROW EXECUTE FUNCTION update_updated_at();
CREATE TRIGGER contact_updated_at BEFORE UPDATE ON contact FOR EACH ROW EXECUTE FUNCTION update_updated_at();
CREATE TRIGGER product_updated_at BEFORE UPDATE ON product FOR EACH ROW EXECUTE FUNCTION update_updated_at();
CREATE TRIGGER transaction_updated_at BEFORE UPDATE ON "transaction" FOR EACH ROW EXECUTE FUNCTION update_updated_at();

CREATE SEQUENCE IF NOT EXISTS receipt_seq START 1;

-- 0900_stock_parts.sql
-- Jednoduchá evidence materiálu / náhradních dílů v zásobě.
--
-- Díl se do zásoby dostane buď z položky přijaté faktury (purchase_invoice_id +
-- source_order_index), nebo ručně. Ze zásoby se odepisuje „použitím" (stock_issues).
-- Zbývající množství = quantity - SUM(stock_issues.quantity). Bez oceňování
-- (FIFO/průměr) a bez vazby na účetnictví či DPH — čistě množstevní evidence.
--
-- Číslo 0900 je záměrně mimo běžnou řadu MyInvoice, aby nekolidovalo
-- s budoucími migracemi upstreamu.

CREATE TABLE IF NOT EXISTS stock_items (
    id                      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    supplier_id             INT UNSIGNED NOT NULL,
    purchase_invoice_id     BIGINT UNSIGNED NULL,
    -- Pořadí položky na přijaté faktuře (purchase_invoice_items.order_index).
    -- Položky faktury se při editaci přepisují (mění se id), proto se váže na pořadí.
    source_order_index      INT NULL,
    code                    VARCHAR(50) NULL,
    name                    VARCHAR(255) NOT NULL,
    unit                    VARCHAR(20) NOT NULL DEFAULT 'ks',
    quantity                DECIMAL(12,3) NOT NULL,
    unit_price_without_vat  DECIMAL(12,2) NULL,
    currency_code           CHAR(3) NULL,
    received_on             DATE NOT NULL,
    note                    VARCHAR(500) NULL,
    created_by              BIGINT UNSIGNED NULL,
    created_at              TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at              TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_stock_items_list (supplier_id, received_on),
    KEY idx_stock_items_purchase (purchase_invoice_id, source_order_index),
    CONSTRAINT fk_stock_item_supplier
        FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
    CONSTRAINT fk_stock_item_purchase
        FOREIGN KEY (purchase_invoice_id) REFERENCES purchase_invoices(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_issues (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    supplier_id     INT UNSIGNED NOT NULL,
    stock_item_id   BIGINT UNSIGNED NOT NULL,
    quantity        DECIMAL(12,3) NOT NULL,
    issued_on       DATE NOT NULL,
    -- Volitelně zákazník (clients.id), u kterého byl díl použit.
    client_id       BIGINT UNSIGNED NULL,
    note            VARCHAR(500) NULL,
    created_by      BIGINT UNSIGNED NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_stock_issues_item (stock_item_id, issued_on),
    KEY idx_stock_issues_client (client_id),
    KEY idx_stock_issues_supplier (supplier_id, issued_on),
    CONSTRAINT fk_stock_issue_item
        FOREIGN KEY (stock_item_id) REFERENCES stock_items(id) ON DELETE CASCADE,
    CONSTRAINT fk_stock_issue_client
        FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

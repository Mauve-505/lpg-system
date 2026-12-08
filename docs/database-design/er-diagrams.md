# ER Diagrams (Conceptual / Logical / Physical)

These diagrams are based on the actual schema (`database/schema.sql` + migrations) and handler behavior. Relationships not enforced by a physical foreign key are labeled in notes.

## A. Conceptual ER Diagram (business view)

```mermaid
erDiagram
    BRANCH ||--o{ USER : employs
    BRANCH ||--o{ CUSTOMER : home_branch
    CUSTOMER ||--o| USER : has_login
    BRANCH ||--o{ BRANCH_PRICE : sets
    CYLINDER_SIZE ||--o{ BRANCH_PRICE : priced_as
    BRANCH ||--o{ STOCK_MOVEMENT : records
    CYLINDER_SIZE ||--o{ STOCK_MOVEMENT : affects
    BRANCH ||--|| STOCK_LOCK : locks_per_size
    CYLINDER_SIZE ||--|| STOCK_LOCK : locked_per_branch

    BRANCH ||--o{ PLANT_DELIVERY : receives
    PLANT_DELIVERY ||--o{ PLANT_DELIVERY_ITEM : contains
    CYLINDER_SIZE ||--o{ PLANT_DELIVERY_ITEM : delivered_as

    CUSTOMER ||--o{ ORDER : places
    BRANCH ||--o{ ORDER : fulfills
    ORDER ||--o{ ORDER_ITEM : contains
    CYLINDER_SIZE ||--o{ ORDER_ITEM : ordered_as
    ORDER ||--o| SALE : fulfilled_by

    BRANCH ||--o{ SALE : records
    CUSTOMER ||--o{ SALE : buys
    SALE ||--o{ SALE_ITEM : contains
    CYLINDER_SIZE ||--o{ SALE_ITEM : sold_as

    ORDER ||--o| PAYMENT_REFERENCE : uses
    SALE ||--o| PAYMENT_REFERENCE : uses

    BRANCH ||--o{ STOCK_ADJUSTMENT : adjusts
    CYLINDER_SIZE ||--o{ STOCK_ADJUSTMENT : adjusted

    BRANCH ||--o{ STOCK_TRANSFER : sends_from
    BRANCH ||--o{ STOCK_TRANSFER : receives_to
    STOCK_TRANSFER ||--o{ STOCK_TRANSFER_ITEM : contains
    CYLINDER_SIZE ||--o{ STOCK_TRANSFER_ITEM : transferred_as

    USER ||--o{ AUDIT_LOG : performs
    BRANCH ||--o{ AUDIT_LOG : scoped_to

    BRANCH {
      string name
      string code
      string service_area
      decimal fees
    }
    USER {
      string name
      string username
      string role
    }
    CUSTOMER {
      string name
      string contact
      string address
    }
    CYLINDER_SIZE {
      string label
      decimal default_price
    }
    ORDER {
      string order_no
      string status
      string payment_status
      decimal total
    }
    SALE {
      string sale_no
      date sale_date
      decimal total
      bool is_void
    }
    STOCK_MOVEMENT {
      date move_date
      string ref_type
      int full_change
      int empty_change
    }
    STOCK_TRANSFER {
      string transfer_no
      string status
    }
```

Concept notes:
- "Order fulfilled_by Sale" is 0..1 to 0..1 in business terms: one delivered order links to one sale; one active sale links to one order. Voided sales keep historical order_id but are no longer the active link.
- `Payment Reference` is used by GCash/Maya only (cash has no reference row).

## B. Logical ER Diagram (keys/relationships)

```mermaid
erDiagram
    BRANCHES ||--o{ USERS : "branch_id"
    BRANCHES ||--o{ CUSTOMERS : "branch_id"
    CUSTOMERS ||--o| USERS : "customer_id"
    USERS ||--o| BRANCHES : "branch_admin_id (nullable)"

    BRANCHES ||--o{ BRANCH_PRICES : "branch_id"
    CYLINDER_SIZES ||--o{ BRANCH_PRICES : "size_id"

    BRANCHES ||--o{ STOCK_MOVEMENTS : "branch_id"
    CYLINDER_SIZES ||--o{ STOCK_MOVEMENTS : "size_id"
    USERS ||--o{ STOCK_MOVEMENTS : "created_by"

    BRANCHES ||--o{ STOCK_LOCKS : "branch_id"
    CYLINDER_SIZES ||--o{ STOCK_LOCKS : "size_id"

    BRANCHES ||--o{ PLANT_DELIVERIES : "branch_id"
    PLANT_DELIVERIES ||--o{ PLANT_DELIVERY_ITEMS : "delivery_id"
    CYLINDER_SIZES ||--o{ PLANT_DELIVERY_ITEMS : "size_id"
    USERS ||--o{ PLANT_DELIVERIES : "received_by/voided_by"

    BRANCHES ||--o{ SALES : "branch_id"
    CUSTOMERS ||--o{ SALES : "customer_id"
    USERS ||--o{ SALES : "created_by/voided_by"
    SALES ||--o{ SALE_ITEMS : "sale_id"
    CYLINDER_SIZES ||--o{ SALE_ITEMS : "size_id"

    BRANCHES ||--o{ ORDERS : "branch_id"
    CUSTOMERS ||--o{ ORDERS : "customer_id"
    ORDERS ||--o{ ORDER_ITEMS : "order_id"
    CYLINDER_SIZES ||--o{ ORDER_ITEMS : "size_id"
    SALES ||--o| ORDERS : "sale_id FK (unique)"
    USERS ||--o{ ORDERS : "rider/verified/created"

    ORDERS ||--o| PAYMENT_REFERENCES : "order_id"
    SALES ||--o| PAYMENT_REFERENCES : "sale_id"

    BRANCHES ||--o{ STOCK_ADJUSTMENTS : "branch_id"
    CYLINDER_SIZES ||--o{ STOCK_ADJUSTMENTS : "size_id"
    USERS ||--o{ STOCK_ADJUSTMENTS : "created_by/voided_by"

    BRANCHES ||--o{ STOCK_TRANSFERS : "from_branch_id"
    BRANCHES ||--o{ STOCK_TRANSFERS : "to_branch_id"
    STOCK_TRANSFERS ||--o{ STOCK_TRANSFER_ITEMS : "transfer_id"
    CYLINDER_SIZES ||--o{ STOCK_TRANSFER_ITEMS : "size_id"
    USERS ||--o{ STOCK_TRANSFERS : "requested/approved/shipped/received/cancelled"

    USERS ||--o{ AUDIT_LOG : "user_id"
    BRANCHES ||--o{ AUDIT_LOG : "branch_id"
    USERS ||--o{ PHONE_VERIFICATIONS : "user_id"
```

Logical notes (not physical FK):
- `stock_movements.ref_type + ref_id` logically reference delivery/sale/adjustment/transfer/opening/void records (polymorphic).
- `sales.order_id` logically references `orders.id` for history, but there is **no FK**; active linkage is enforced by `sales.active_order_id` unique + app transaction and `orders.sale_id` unique FK.
- `audit_log.entity/entity_id` is a polymorphic logical reference.
- `login_attempts.username` is not an FK.

## C. Physical ER Diagram (actual MySQL/MariaDB)

```mermaid
erDiagram
    branches {
        INT id PK
        VARCHAR_100 name
        VARCHAR_20 code UK
        VARCHAR_200 address "NULL"
        VARCHAR_160 street "NULL"
        VARCHAR_100 barangay "NULL"
        VARCHAR_100 city "NULL"
        VARCHAR_100 province "NULL"
        VARCHAR_100 region "NULL"
        VARCHAR_20 postal_code "NULL"
        DECIMAL_10_7 latitude "NULL"
        DECIMAL_10_7 longitude "NULL"
        VARCHAR_40 contact_phone "NULL"
        VARCHAR_80 gcash_number "NULL"
        VARCHAR_100 gcash_account_name "NULL"
        VARCHAR_80 maya_number "NULL"
        VARCHAR_100 maya_account_name "NULL"
        VARCHAR_500 service_area_notes "NULL"
        TEXT service_area_cities "NULL"
        VARCHAR_200 operating_hours "NULL"
        TIME cutoff_time "NULL"
        INT max_order_qty "DEFAULT 20"
        DECIMAL_10_2 rush_fee "DEFAULT 50"
        DECIMAL_10_2 outside_zone_fee "DEFAULT 0"
        INT branch_admin_id FK "NULL"
        TINYINT_1 is_active "DEFAULT 1"
        INT created_by FK "NULL"
        DATETIME created_at
        DATETIME updated_at
    }

    users {
        INT id PK
        VARCHAR_100 name
        VARCHAR_60 first_name "NULL"
        VARCHAR_60 middle_name "NULL"
        VARCHAR_60 last_name "NULL"
        VARCHAR_20 name_suffix "NULL"
        VARCHAR_50 username UK
        VARCHAR_255 password_hash
        ENUM role "owner/branch_admin/staff/delivery/customer"
        INT customer_id FK "NULL"
        INT branch_id FK "NULL"
        VARCHAR_40 phone "NULL"
        TINYINT_1 must_change_password "DEFAULT 0"
        INT session_version "DEFAULT 1"
        TINYINT_1 is_active "DEFAULT 1"
        DATETIME last_login_at "NULL"
        DATETIME created_at
        DATETIME updated_at
    }

    customers {
        INT id PK
        INT branch_id FK "NULL"
        VARCHAR_100 name
        VARCHAR_60 first_name "NULL"
        VARCHAR_60 middle_name "NULL"
        VARCHAR_60 last_name "NULL"
        VARCHAR_20 name_suffix "NULL"
        VARCHAR_50 contact "NULL"
        VARCHAR_200 address "NULL"
        VARCHAR_160 street "NULL"
        VARCHAR_100 barangay "NULL"
        VARCHAR_100 city "NULL"
        VARCHAR_100 province "NULL"
        VARCHAR_100 region "NULL"
        VARCHAR_20 postal_code "NULL"
        DECIMAL_10_7 latitude "NULL"
        DECIMAL_10_7 longitude "NULL"
        TINYINT_1 is_active "DEFAULT 1"
        DATETIME created_at
        DATETIME updated_at
    }

    cylinder_sizes {
        INT id PK
        VARCHAR_30 label UK
        DECIMAL_10_2 selling_price "DEFAULT 0"
        DECIMAL_10_2 deposit_amount "DEFAULT 0"
        ENUM valve_type "snap_on/pol/both/unspecified"
        TINYINT_1 is_active "DEFAULT 1"
        DATETIME created_at
    }

    branch_prices {
        INT branch_id PK_FK
        INT size_id PK_FK
        DECIMAL_10_2 price
        INT updated_by FK "NULL"
        DATETIME updated_at
    }

    stock_locks {
        INT branch_id PK_FK
        INT size_id PK_FK
        DATETIME updated_at
    }

    stock_movements {
        BIGINT id PK
        INT branch_id FK
        DATE move_date
        INT size_id FK
        ENUM ref_type "delivery/sale/adjustment/transfer/opening/void"
        INT ref_id "NO FK (polymorphic)"
        INT full_change "DEFAULT 0"
        INT empty_change "DEFAULT 0"
        INT out_change "DEFAULT 0"
        VARCHAR_200 note "NULL"
        INT created_by FK "NULL"
        DATETIME created_at
    }

    orders {
        INT id PK
        INT branch_id FK
        VARCHAR_30 order_no UK "NULL"
        INT customer_id FK
        ENUM payment_method "cash/gcash/maya"
        VARCHAR_80 payment_reference "NULL"
        ENUM payment_status "unpaid/pending_verification/verified/rejected/paid"
        INT payment_verified_by FK "NULL"
        DATETIME payment_verified_at "NULL"
        VARCHAR_80 idempotency_key UK "NULL"
        VARCHAR_200 notes "NULL"
        ENUM status "pending/approved/delivered/cancelled"
        DATE order_date
        DATE requested_date "NULL"
        VARCHAR_40 time_slot "NULL"
        VARCHAR_200 delivery_address "NULL"
        VARCHAR_160 delivery_street "NULL"
        VARCHAR_100 delivery_barangay "NULL"
        VARCHAR_100 delivery_city "NULL"
        VARCHAR_100 delivery_province "NULL"
        VARCHAR_100 delivery_region "NULL"
        VARCHAR_20 delivery_postal_code "NULL"
        DECIMAL_10_7 delivery_latitude "NULL"
        DECIMAL_10_7 delivery_longitude "NULL"
        ENUM valve_type "snap_on/pol/na"
        TINYINT_1 is_rush "DEFAULT 0"
        DECIMAL_10_2 rush_fee "DEFAULT 0"
        TINYINT_1 is_outside_zone "DEFAULT 0"
        DECIMAL_10_2 outside_zone_fee "DEFAULT 0"
        DECIMAL_12_2 subtotal "DEFAULT 0"
        DECIMAL_12_2 deposit_total "DEFAULT 0"
        DECIMAL_12_2 total_amount "DEFAULT 0"
        INT sale_id FK_UK "NULL UNIQUE uq_orders_sale_id"
        INT rider_id FK "NULL"
        VARCHAR_255 proof_of_delivery "NULL"
        DATETIME delivered_at "NULL"
        INT created_by FK "NULL"
        DATETIME created_at
        DATETIME updated_at
        INT size_id "NULL legacy"
        INT qty "NULL legacy"
    }

    order_items {
        INT id PK
        INT order_id FK
        INT size_id FK
        INT qty
        DECIMAL_10_2 unit_price
        DECIMAL_10_2 deposit_amount "DEFAULT 0"
        DECIMAL_12_2 line_total "DEFAULT 0"
    }

    sales {
        INT id PK
        INT branch_id FK
        VARCHAR_30 sale_no UK "NULL"
        DATE sale_date
        INT customer_id FK "NULL"
        ENUM payment_method "cash/gcash/maya"
        VARCHAR_80 payment_reference "NULL"
        VARCHAR_80 idempotency_key UK "NULL"
        DECIMAL_12_2 subtotal "DEFAULT 0"
        DECIMAL_12_2 deposit_total "DEFAULT 0"
        TINYINT_1 is_rush "DEFAULT 0"
        DECIMAL_10_2 rush_fee "DEFAULT 0"
        TINYINT_1 is_outside_zone "DEFAULT 0"
        DECIMAL_10_2 outside_zone_fee "DEFAULT 0"
        DECIMAL_12_2 total_amount "DEFAULT 0"
        INT order_id "NULL NO FK (history link)"
        INT active_order_id "GENERATED STORED UNIQUE"
        INT created_by FK
        TINYINT_1 is_void "DEFAULT 0"
        DATETIME voided_at "NULL"
        INT voided_by FK "NULL"
        VARCHAR_200 void_reason "NULL"
        DATETIME created_at
    }

    sale_items {
        INT id PK
        INT sale_id FK
        INT size_id FK
        INT qty
        DECIMAL_10_2 unit_price
        INT empties_received "DEFAULT 0"
        DECIMAL_10_2 deposit_amount "DEFAULT 0"
        DECIMAL_12_2 line_total "DEFAULT 0"
    }

    payment_references {
        ENUM method PK "gcash/maya"
        VARCHAR_80 reference_no PK
        INT order_id FK_UK "NULL"
        INT sale_id FK_UK "NULL"
        DATETIME created_at
    }

    plant_deliveries {
        INT id PK
        INT branch_id FK
        DATE delivery_date
        VARCHAR_50 receipt_no "UK with branch_id"
        VARCHAR_120 supplier "NULL"
        VARCHAR_200 remarks "NULL"
        INT received_by FK
        TINYINT_1 is_void "DEFAULT 0"
        DATETIME voided_at "NULL"
        INT voided_by FK "NULL"
        VARCHAR_200 void_reason "NULL"
        DATETIME created_at
    }

    plant_delivery_items {
        INT id PK
        INT delivery_id FK
        INT size_id FK
        INT full_received "DEFAULT 0"
        INT empties_returned "DEFAULT 0"
    }

    stock_adjustments {
        INT id PK
        INT branch_id FK
        DATE adj_date
        INT size_id FK
        VARCHAR_50 reason
        VARCHAR_200 note "NULL"
        INT full_change "DEFAULT 0"
        INT empty_change "DEFAULT 0"
        INT created_by FK
        TINYINT_1 is_void "DEFAULT 0"
        DATETIME voided_at "NULL"
        INT voided_by FK "NULL"
        VARCHAR_200 void_reason "NULL"
        DATETIME created_at
    }

    stock_transfers {
        INT id PK
        VARCHAR_30 transfer_no UK
        INT from_branch_id FK
        INT to_branch_id FK
        ENUM status "requested/approved/in_transit/received/cancelled"
        VARCHAR_200 notes "NULL"
        VARCHAR_80 idempotency_key UK "NULL"
        INT requested_by FK
        DATETIME requested_at
        INT approved_by FK "NULL"
        DATETIME approved_at "NULL"
        INT shipped_by FK "NULL"
        DATETIME shipped_at "NULL"
        INT received_by FK "NULL"
        DATETIME received_at "NULL"
        INT cancelled_by FK "NULL"
        DATETIME cancelled_at "NULL"
        VARCHAR_200 cancel_reason "NULL"
        VARCHAR_200 shortage_note "NULL"
    }

    stock_transfer_items {
        INT id PK
        INT transfer_id FK
        INT size_id FK
        INT qty_full "DEFAULT 0"
        INT qty_empty "DEFAULT 0"
        INT received_full "NULL"
        INT received_empty "NULL"
    }

    payments {
        INT id PK
        INT branch_id FK
        VARCHAR_30 payment_no UK "NULL"
        INT customer_id FK
        DATE payment_date
        DECIMAL_12_2 amount
        ENUM method "cash/gcash/maya/bank/other"
        VARCHAR_80 reference_no "NULL"
        VARCHAR_200 notes "NULL"
        INT created_by FK
        TINYINT_1 is_void "DEFAULT 0"
        DATETIME voided_at "NULL"
        INT voided_by FK "NULL"
        VARCHAR_200 void_reason "NULL"
        DATETIME created_at
    }

    audit_log {
        BIGINT id PK
        INT user_id FK "NULL"
        INT branch_id FK "NULL"
        VARCHAR_50 action
        VARCHAR_50 entity
        VARCHAR_50 entity_id "NULL"
        JSON old_values "NULL"
        JSON new_values "NULL"
        VARCHAR_45 ip "NULL"
        DATETIME created_at
    }

    login_attempts {
        BIGINT id PK
        ENUM action "login/signup/password_reset"
        VARCHAR_45 ip
        VARCHAR_80 username "NULL"
        TINYINT_1 success "DEFAULT 0"
        VARCHAR_255 user_agent "NULL"
        DATETIME created_at
    }

    phone_verifications {
        BIGINT id PK
        INT user_id FK "NULL"
        VARCHAR_40 phone
        CHAR_64 code_hash
        ENUM purpose "signup/phone_change/password_reset"
        TINYINT attempts "DEFAULT 0"
        DATETIME expires_at
        DATETIME consumed_at "NULL"
        DATETIME created_at
    }

    schema_migrations {
        VARCHAR_50 version PK
        DATETIME applied_at
    }

    branches ||--o{ users : "users.branch_id"
    branches ||--o{ customers : "customers.branch_id"
    customers ||--o| users : "users.customer_id"
    users ||--o| branches : "branches.branch_admin_id"
    users ||--o{ branches : "branches.created_by"

    branches ||--o{ branch_prices : "branch_id"
    cylinder_sizes ||--o{ branch_prices : "size_id"
    users ||--o{ branch_prices : "updated_by"

    branches ||--o{ stock_locks : "branch_id"
    cylinder_sizes ||--o{ stock_locks : "size_id"

    branches ||--o{ stock_movements : "branch_id"
    cylinder_sizes ||--o{ stock_movements : "size_id"
    users ||--o{ stock_movements : "created_by"

    branches ||--o{ plant_deliveries : "branch_id"
    users ||--o{ plant_deliveries : "received_by/voided_by"
    plant_deliveries ||--o{ plant_delivery_items : "delivery_id"
    cylinder_sizes ||--o{ plant_delivery_items : "size_id"

    branches ||--o{ sales : "branch_id"
    customers ||--o{ sales : "customer_id"
    users ||--o{ sales : "created_by/voided_by"
    sales ||--o{ sale_items : "sale_id"
    cylinder_sizes ||--o{ sale_items : "size_id"

    branches ||--o{ orders : "branch_id"
    customers ||--o{ orders : "customer_id"
    sales ||--o| orders : "orders.sale_id (UNIQUE FK)"
    users ||--o{ orders : "rider/verified/created_by"
    orders ||--o{ order_items : "order_id"
    cylinder_sizes ||--o{ order_items : "size_id"

    orders ||--o| payment_references : "order_id"
    sales ||--o| payment_references : "sale_id"

    branches ||--o{ stock_adjustments : "branch_id"
    cylinder_sizes ||--o{ stock_adjustments : "size_id"
    users ||--o{ stock_adjustments : "created_by/voided_by"

    branches ||--o{ stock_transfers : "from_branch_id"
    branches ||--o{ stock_transfers : "to_branch_id"
    users ||--o{ stock_transfers : "requested/approved/shipped/received/cancelled"
    stock_transfers ||--o{ stock_transfer_items : "transfer_id"
    cylinder_sizes ||--o{ stock_transfer_items : "size_id"

    branches ||--o{ payments : "branch_id"
    customers ||--o{ payments : "customer_id"
    users ||--o{ payments : "created_by/voided_by"

    users ||--o{ audit_log : "user_id"
    branches ||--o{ audit_log : "branch_id"

    users ||--o{ phone_verifications : "user_id"
```

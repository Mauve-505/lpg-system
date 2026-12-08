-- ============================================================================
--  010_sale_order_uniqueness_down.sql
--
--  Removes DB-level uniqueness for sale/order linkage.
-- ============================================================================

USE lpg_db;
SET NAMES utf8mb4;

ALTER TABLE orders
  ADD INDEX idx_orders_sale_id (sale_id),
  DROP INDEX uq_orders_sale_id;

ALTER TABLE sales
  DROP INDEX uq_sales_active_order,
  DROP COLUMN active_order_id;

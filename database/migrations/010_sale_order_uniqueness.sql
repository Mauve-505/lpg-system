-- ============================================================================
--  010_sale_order_uniqueness.sql
--
--  DB-level protection against duplicate active sales for the same order.
--  A voided sale keeps its order_id for history, but only one non-void sale may
--  reference an order at a time. orders.sale_id is also made unique so one sale
--  cannot be linked to multiple orders.
--
--  PREFLIGHT / MANUAL RESOLUTION (no records are auto-modified or deleted)
--  -----------------------------------------------------------------------
--  This migration refuses to run when conflicting records exist.
--
--  Inspect duplicate active sales per order:
--    SELECT order_id, COUNT(*) AS active_sales, GROUP_CONCAT(id ORDER BY id) AS sale_ids
--    FROM sales
--    WHERE order_id IS NOT NULL AND is_void = 0
--    GROUP BY order_id
--    HAVING COUNT(*) > 1;
--
--  Inspect duplicate non-null order sale links:
--    SELECT sale_id, COUNT(*) AS orders_linked, GROUP_CONCAT(id ORDER BY id) AS order_ids
--    FROM orders
--    WHERE sale_id IS NOT NULL
--    GROUP BY sale_id
--    HAVING COUNT(*) > 1;
--
--  Resolution (manual, auditable):
--    1. Determine the canonical sale/order link from business records.
--    2. For extra active sales on the same order: void the incorrect sale using
--       the normal app void flow (preserves stock/audit) or, if already invalid,
--       record the decision in audit_log before any manual correction.
--    3. For duplicate order->sale links: keep the correct order.sale_id and
--       manually correct the incorrect order after documenting the reason.
--    4. Re-run: php database/migrate.php (take/keep backup first).
--
--  Apply with:  php database/migrate.php
--  Rollback:   010_sale_order_uniqueness_down.sql
-- ============================================================================
-- preflight-sql: SELECT (SELECT COUNT(*) FROM (SELECT order_id FROM sales WHERE order_id IS NOT NULL AND is_void = 0 GROUP BY order_id HAVING COUNT(*) > 1) dup_sales) + (SELECT COUNT(*) FROM (SELECT sale_id FROM orders WHERE sale_id IS NOT NULL GROUP BY sale_id HAVING COUNT(*) > 1) dup_orders)
-- preflight-message: Migration 010 blocked: duplicate active sales per order or duplicate non-null order sale links found. Inspect sales: SELECT order_id, COUNT(*) c, GROUP_CONCAT(id) ids FROM sales WHERE order_id IS NOT NULL AND is_void=0 GROUP BY order_id HAVING COUNT(*)>1; Inspect orders: SELECT sale_id, COUNT(*) c, GROUP_CONCAT(id) ids FROM orders WHERE sale_id IS NOT NULL GROUP BY sale_id HAVING COUNT(*)>1; Resolve manually (no auto delete/merge) then rerun after backup.

USE lpg_db;
SET NAMES utf8mb4;

ALTER TABLE sales
  ADD COLUMN active_order_id INT GENERATED ALWAYS AS (
    CASE WHEN is_void = 0 AND order_id IS NOT NULL THEN order_id ELSE NULL END
  ) STORED,
  ADD UNIQUE KEY uq_sales_active_order (active_order_id);

ALTER TABLE orders
  ADD UNIQUE KEY uq_orders_sale_id (sale_id);

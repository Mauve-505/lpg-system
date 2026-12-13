-- Link the reverse order reference: sales.order_id -> orders.id.
--
-- orders.sale_id already has a foreign key to sales. This adds the other
-- direction so a sale can never point at a missing order. The column is
-- nullable (walk-in sales have no order), and ON DELETE SET NULL matches
-- orders.sale_id so removing one side never deletes a financial record.
--
-- preflight-sql: SELECT COUNT(*) FROM sales s LEFT JOIN orders o ON o.id = s.order_id WHERE s.order_id IS NOT NULL AND o.id IS NULL
-- preflight-message: Some sales reference orders that do not exist. Repair sales.order_id before running migration 011.
ALTER TABLE sales
  ADD INDEX idx_sales_order (order_id),
  ADD CONSTRAINT fk_sales_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL;

-- Roll back 011_sales_order_fk.
ALTER TABLE sales
  DROP FOREIGN KEY fk_sales_order,
  DROP INDEX idx_sales_order;

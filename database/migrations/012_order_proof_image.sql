-- Store the filename of an uploaded proof-of-delivery photo on the order.
-- The file itself lives in api/storage/proofs and is only served through the
-- authorised GET /api/orders/{id}/proof endpoint.
ALTER TABLE orders ADD COLUMN proof_image VARCHAR(255) NULL AFTER proof_of_delivery;

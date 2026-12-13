-- Roll back 012_order_proof_image. Uploaded files are left in
-- api/storage/proofs for manual cleanup.
ALTER TABLE orders DROP COLUMN proof_image;

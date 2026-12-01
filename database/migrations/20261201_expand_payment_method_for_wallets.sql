ALTER TABLE payment
    MODIFY COLUMN payment_method VARCHAR(50) NOT NULL;

UPDATE payment
SET payment_method = 'E-Wallet'
WHERE payment_method = ''
  AND reference_number IS NOT NULL
  AND reference_number <> '';

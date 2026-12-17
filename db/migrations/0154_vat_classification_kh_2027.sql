ALTER TABLE vat_classifications
    DROP CONSTRAINT IF EXISTS chk_vatcls_kh_bad_debt,
    ADD CONSTRAINT chk_vatcls_kh_bad_debt CHECK (
        kh_bad_debt IS NULL
        OR (kh_bad_debt IN ('N', 'P', 'A', 'L', 'F', 'S') AND (kh_bad_debt <> 'F' OR direction = 'sale'))
    );

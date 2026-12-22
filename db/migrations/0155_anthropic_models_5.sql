-- AI extrakce: přechod na aktuální modely Claude.
-- Uložená volba se převede na nástupce ve stejné třídě (Haiku / Sonnet / Opus).

ALTER TABLE supplier
    MODIFY COLUMN anthropic_default_model VARCHAR(64) NULL
        DEFAULT 'claude-haiku-5-5'
        COMMENT 'Default Claude model pro AI extrakci';

UPDATE supplier SET anthropic_default_model = 'claude-haiku-5-5'  WHERE anthropic_default_model = 'claude-haiku-4-5';
UPDATE supplier SET anthropic_default_model = 'claude-sonnet-5-6' WHERE anthropic_default_model = 'claude-sonnet-4-6';
UPDATE supplier SET anthropic_default_model = 'claude-opus-5-6'   WHERE anthropic_default_model = 'claude-opus-4-7';

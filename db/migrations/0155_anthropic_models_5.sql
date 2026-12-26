-- AI extrakce: přechod na aktuální modely Claude.
-- Stávající Opus zůstává kvůli odlišným podmínkám uchovávání dat.

ALTER TABLE supplier
    MODIFY COLUMN anthropic_default_model VARCHAR(64) NULL
        DEFAULT 'claude-haiku-5-5'
        COMMENT 'Default Claude model pro AI extrakci';

UPDATE supplier SET anthropic_default_model = 'claude-haiku-5-5'  WHERE anthropic_default_model = 'claude-haiku-4-5';
UPDATE supplier SET anthropic_default_model = 'claude-sonnet-5-6' WHERE anthropic_default_model = 'claude-sonnet-4-6';

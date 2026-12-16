-- Percent-encoded non-ASCII paths (e.g. Korean slugs: 9 characters per syllable) quickly exceeded 170,
-- and RFC 5321 allows e-mail addresses of up to 254 characters.
-- Index read_index (site, path, creation_date) stays below the 3072 byte key limit: (255 + 500) * 4 + 4.
-- Apply before deploying the PHP code that accepts the longer values.
ALTER TABLE comments
    MODIFY COLUMN path varchar(500) NOT NULL,
    MODIFY COLUMN email varchar(254) DEFAULT NULL;

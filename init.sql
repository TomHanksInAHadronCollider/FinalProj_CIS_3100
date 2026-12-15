-- Smart Asset Platform schema (PostgreSQL 16 + pgvector).
-- Idempotent: docker-compose runs it on the database's first boot, and both
-- containers re-apply it at startup (shared/migrate.php, under an advisory
-- lock) so Cloud SQL gets exactly the same schema.

CREATE EXTENSION IF NOT EXISTS vector;

CREATE TABLE IF NOT EXISTS assets (
    id                   UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    filename             VARCHAR(255) NOT NULL,
    mime_type            VARCHAR(100),
    kind                 VARCHAR(10)  CHECK (kind IN ('image', 'pdf', 'audio')),
    size_bytes           BIGINT,
    storage_uri          TEXT,
    service              VARCHAR(50)  NOT NULL DEFAULT 'media-insights',

    -- UPLOADING -> PENDING -> PROCESSING -> COMPLETED | FAILED
    -- REJECTED = refused at upload (unsupported type, wrong service, too large)
    status               VARCHAR(20)  NOT NULL DEFAULT 'UPLOADING'
                         CHECK (status IN ('UPLOADING','PENDING','PROCESSING','COMPLETED','FAILED','REJECTED')),
    attempts             INT          NOT NULL DEFAULT 0,
    next_attempt_at      TIMESTAMPTZ,
    locked_at            TIMESTAMPTZ,
    error                TEXT,

    -- AI output: key fields as columns for the dashboard, full validated JSON in extracted_metadata
    title                TEXT,
    summary              TEXT,
    tags                 JSONB        NOT NULL DEFAULT '[]'::jsonb,
    transcript           TEXT,
    extracted_metadata   JSONB,
    model_version        VARCHAR(100),

    -- 768-d text embeddings + 1408-d multimodal (image/text, same space) embeddings
    text_embedding       vector(768),
    multimodal_embedding vector(1408),

    created_at           TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at           TIMESTAMPTZ  NOT NULL DEFAULT now(),
    processed_at         TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS assets_queue_idx   ON assets (status, next_attempt_at, created_at);
CREATE INDEX IF NOT EXISTS assets_created_idx ON assets (created_at DESC);
CREATE INDEX IF NOT EXISTS assets_tags_gin    ON assets USING gin (tags);

-- HNSW approximate-nearest-neighbour indexes (cosine distance, operator <=>)
CREATE INDEX IF NOT EXISTS assets_text_embedding_hnsw
    ON assets USING hnsw (text_embedding vector_cosine_ops) WITH (m = 16, ef_construction = 64);
CREATE INDEX IF NOT EXISTS assets_multimodal_embedding_hnsw
    ON assets USING hnsw (multimodal_embedding vector_cosine_ops) WITH (m = 16, ef_construction = 64);

-- Fixed-window rate limiting shared by every app-processor instance
CREATE TABLE IF NOT EXISTS rate_limits (
    bucket        VARCHAR(200) NOT NULL,
    window_start  TIMESTAMPTZ  NOT NULL,
    hits          INT          NOT NULL DEFAULT 0,
    PRIMARY KEY (bucket, window_start)
);

CREATE OR REPLACE FUNCTION assets_touch_updated_at() RETURNS trigger AS $$
BEGIN
    NEW.updated_at := now();
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS assets_touch_updated_at ON assets;
CREATE TRIGGER assets_touch_updated_at
    BEFORE UPDATE ON assets
    FOR EACH ROW EXECUTE FUNCTION assets_touch_updated_at();

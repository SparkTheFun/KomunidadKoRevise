ALTER TABLE subdivision_application_documents
    ADD COLUMN IF NOT EXISTS ocr_status VARCHAR(32) NOT NULL DEFAULT 'not_scanned',
    ADD COLUMN IF NOT EXISTS ocr_confidence NUMERIC(5, 2) NULL,
    ADD COLUMN IF NOT EXISTS ocr_flags JSONB NOT NULL DEFAULT '[]'::jsonb;

ALTER TABLE subdivision_application_documents
    ADD CONSTRAINT subdivision_application_documents_ocr_status_check
    CHECK (ocr_status IN ('not_scanned', 'clear', 'needs_review', 'ocr_unavailable'));

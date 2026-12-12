-- Trace ID of an import: a tracking number to find it from where it came from (Email Collector: the mail's Message-ID,
-- as it is in the header). No index yet: the list searches with LIKE '%...%'; an exact lookup (API idempotency) can add
-- one later. The module loader accepts the duplicate-column error on later activations.
ALTER TABLE llx_auvorechnungsimport_importedinvoice ADD COLUMN trace_id varchar(255) NULL;

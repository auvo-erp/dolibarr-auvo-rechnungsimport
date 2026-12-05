-- Trace ID of an import: a tracking number to find it from where it came from (Email Collector: the mail's Message-ID,
-- as it is in the header). The module loader accepts the duplicate-column and duplicate-index errors on later
-- activations.
ALTER TABLE llx_auvorechnungsimport_importedinvoice ADD COLUMN trace_id varchar(255) NULL;
ALTER TABLE llx_auvorechnungsimport_importedinvoice ADD INDEX idx_auvorechnungsimport_importedinvoice_trace_id (entity, trace_id);

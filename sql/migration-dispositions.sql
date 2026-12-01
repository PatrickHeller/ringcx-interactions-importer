-- Disposition-Spalten als virtuelle Spalten aus dem JSON (raw). Für interactions und interactions_realtime.
ALTER TABLE interactions
  ADD COLUMN agent_disposition VARCHAR(128) GENERATED ALWAYS AS (NULLIF(JSON_UNQUOTE(JSON_EXTRACT(raw,'$.agentDisposition')),'null')) VIRTUAL,
  ADD COLUMN system_disposition VARCHAR(128) GENERATED ALWAYS AS (NULLIF(JSON_UNQUOTE(JSON_EXTRACT(raw,'$.systemDisposition')),'null')) VIRTUAL,
  ADD COLUMN agent_notes TEXT GENERATED ALWAYS AS (NULLIF(JSON_UNQUOTE(JSON_EXTRACT(raw,'$.agentNotes')),'null')) VIRTUAL,
  ADD INDEX idx_agent_disposition (agent_disposition);
ALTER TABLE interactions_realtime
  ADD COLUMN agent_disposition VARCHAR(128) GENERATED ALWAYS AS (NULLIF(JSON_UNQUOTE(JSON_EXTRACT(raw,'$.agentDisposition')),'null')) VIRTUAL,
  ADD COLUMN system_disposition VARCHAR(128) GENERATED ALWAYS AS (NULLIF(JSON_UNQUOTE(JSON_EXTRACT(raw,'$.systemDisposition')),'null')) VIRTUAL,
  ADD COLUMN agent_notes TEXT GENERATED ALWAYS AS (NULLIF(JSON_UNQUOTE(JSON_EXTRACT(raw,'$.agentNotes')),'null')) VIRTUAL,
  ADD INDEX idx_agent_disposition (agent_disposition);

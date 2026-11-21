-- v1.2.5: record both the responsible user and the user who performed the action.
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS printed_recorded_by VARCHAR(64) NULL AFTER printed_by;
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS loaded_recorded_by VARCHAR(64) NULL AFTER loaded_by;
-- Normalize only customer company names that contain a space before a comma or no space after it.
UPDATE customers SET company=REGEXP_REPLACE(REGEXP_REPLACE(company,'\\s+,',','),',(?=\\S)',', ') WHERE company REGEXP '\\s,|,[^ ]';

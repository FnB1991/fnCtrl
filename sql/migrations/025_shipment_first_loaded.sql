-- 025: first confirmed loading of a shipment, kept for ever (CRN/PO model, stage 2, invariant I1).
-- Set by mark_loaded() with COALESCE, so it is never cleared, not even by revert_loaded(). A shipment with this value
-- cannot be corrected, whether or not it is loaded now.
-- Re-execution after a partial failure: ADD COLUMN IF NOT EXISTS, and the backfill only touches rows still NULL.
-- Backfill: a shipment that is loaded now, or that has a Loaded or Loading reverted event, gets the earliest such time.
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS first_loaded_at DATETIME NULL;
UPDATE shipments s
   SET s.first_loaded_at = COALESCE(s.loaded_at,
       (SELECT MIN(h.ts) FROM history h WHERE h.sh = s.sh AND h.event_type IN ('Loaded', 'Loading reverted')))
 WHERE s.first_loaded_at IS NULL
   AND (s.loaded_at IS NOT NULL
        OR EXISTS (SELECT 1 FROM history h WHERE h.sh = s.sh AND h.event_type IN ('Loaded', 'Loading reverted')));

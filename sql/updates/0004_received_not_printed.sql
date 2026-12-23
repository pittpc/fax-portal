-- Incoming faxes that came in fine but couldn't be passed on to the client's fax machine (fax box off)
-- were marked Not received, and their PDFs never fetched. They're received: the next check downloads them.
-- Their alerts were already handled, so no emails go out for them.
UPDATE faxes
SET fax_status = 'received', fax_download_attempts = 0, fax_download_error = NULL, fax_updated_at = NOW()
WHERE fax_direction = 'in' AND fax_status = 'failed' AND fax_purged_at IS NULL
  AND UPPER(fax_skyetel_status) IN ('SUCCESS', 'DELIVERED', 'COMPLETED', 'COMPLETE', 'RECEIVED', 'SENT', 'DONE');

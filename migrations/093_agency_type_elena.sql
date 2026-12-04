-- 093 — Agency type "elena" (folder suffix -ELE): the agencies brought by Elena Perfetti (4 Dec 2026, first: ILV Travel).
-- agencies.type is an ENUM. comm_schema() / agency_type_schema() do the same on first use, so running this file is optional;
-- safe to run twice.
ALTER TABLE agencies MODIFY COLUMN type ENUM('savannah','promoservice','lamprati','elena') NOT NULL DEFAULT 'savannah';
UPDATE commercial_referrers SET agency_type = 'elena' WHERE id = 3 AND name LIKE 'Elena%' AND agency_type IS NULL;

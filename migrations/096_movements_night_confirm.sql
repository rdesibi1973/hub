-- Night confirmation of arrivals / departures between 00:00 and 06:00 (21 Dec 2026, GRP2212 Marioni):
-- who confirmed the flight date and the night the driver goes, and when.
-- Also added lazily by ops_movements_schema() (modules/operations/includes/ops_service.php).
ALTER TABLE movements ADD COLUMN night_confirmed_by VARCHAR(100) NULL;
ALTER TABLE movements ADD COLUMN night_confirmed_at DATETIME NULL;

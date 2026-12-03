ALTER TABLE scans
  ADD COLUMN food_info TEXT NULL AFTER description,
  ADD COLUMN habitat TEXT NULL AFTER food_info,
  ADD COLUMN physical_traits TEXT NULL AFTER habitat,
  ADD COLUMN ecosystem_role TEXT NULL AFTER physical_traits;

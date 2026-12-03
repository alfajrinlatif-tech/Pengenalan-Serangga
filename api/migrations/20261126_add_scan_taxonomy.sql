ALTER TABLE scans
  ADD COLUMN taxonomic_rank VARCHAR(48) NOT NULL DEFAULT '' AFTER scientific_name,
  ADD COLUMN taxonomic_order VARCHAR(128) NOT NULL DEFAULT '' AFTER taxonomic_rank,
  ADD COLUMN taxonomic_family VARCHAR(128) NOT NULL DEFAULT '' AFTER taxonomic_order,
  ADD COLUMN taxon_url VARCHAR(512) NOT NULL DEFAULT '' AFTER taxonomic_family,
  ADD COLUMN candidates_json LONGTEXT NULL AFTER taxon_url;

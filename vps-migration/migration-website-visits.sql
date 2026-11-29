-- Website visit counter (website-visit.php). Run once as root: mysql socialflow < migration-website-visits.sql
CREATE TABLE IF NOT EXISTS website_visits_daily (client_id VARCHAR(64) NOT NULL, day DATE NOT NULL, visitors INT NOT NULL DEFAULT 0, pageviews INT NOT NULL DEFAULT 0, PRIMARY KEY (client_id, day)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS website_visitors_seen (client_id VARCHAR(64) NOT NULL, day DATE NOT NULL, vhash CHAR(40) NOT NULL, PRIMARY KEY (client_id, day, vhash)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS website_pages_daily (client_id VARCHAR(64) NOT NULL, day DATE NOT NULL, path VARCHAR(190) NOT NULL, views INT NOT NULL DEFAULT 0, PRIMARY KEY (client_id, day, path)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

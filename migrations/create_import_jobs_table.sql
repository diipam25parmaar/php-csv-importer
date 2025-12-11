CREATE TABLE import_jobs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  file_path VARCHAR(1024) NOT NULL,
  original_filename VARCHAR(255),
  options JSON NULL,
  status ENUM('pending','processing','completed','failed') DEFAULT 'pending',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  started_at TIMESTAMP NULL,
  finished_at TIMESTAMP NULL,
  logs TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

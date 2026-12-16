DROP TABLE IF EXISTS comments;

CREATE TABLE comments (
  `id` int(11) NOT NULL PRIMARY KEY AUTO_INCREMENT,
  `author` varchar(40) NOT NULL,
  `email` varchar(254) DEFAULT NULL,
  `content` text NOT NULL,
  `reply_to` int(11) DEFAULT NULL,
  `site` varchar(255) NOT NULL,
  `path` varchar(500) NOT NULL,
  `page_id` varchar(170) DEFAULT NULL,
  `subscribed` BOOL NOT NULL,
  `unsubscribe_token` varchar(64) NOT NULL,
  `creation_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP(),
  -- don't change the name 'replyTo_refers_to_existing_id' without adapting the referring php code.
  CONSTRAINT replyTo_refers_to_existing_id FOREIGN KEY comments(reply_to) REFERENCES comments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX read_index ON comments (`site`, `path`, `creation_date`);
CREATE INDEX explicit_thread_index ON comments (`site`, `page_id`, `creation_date`);

-- used for rate limiting
DROP TABLE IF EXISTS ip_addresses;

CREATE TABLE ip_addresses (
    `ip_hash` char(64) NOT NULL PRIMARY KEY,
    `creation_date` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

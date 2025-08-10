-- Create categories table
CREATE TABLE IF NOT EXISTS `categories` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `organization_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `name_org_unique` (`name`, `organization_id`),
  KEY `organization_id` (`organization_id`),
  CONSTRAINT `categories_ibfk_1` FOREIGN KEY (`organization_id`) 
    REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Add category_id column to products table if it doesn't exist
SET @dbname = DATABASE();
SET @tablename = 'products';
SET @columnname = 'category_id';
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE
      (TABLE_SCHEMA = @dbname)
      AND (TABLE_NAME = @tablename)
      AND (COLUMN_NAME = @columnname)
  ) > 0,
  'SELECT 1',
  CONCAT('ALTER TABLE ', @tablename, ' ADD COLUMN ', @columnname, ' INT NULL AFTER `category`, ADD CONSTRAINT `fk_products_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL;')
));

PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

-- Migrate existing categories to the new table (one-time migration)
-- This will create entries in the categories table for each unique category in the products table
-- and update the category_id in the products table
INSERT IGNORE INTO categories (name, organization_id)
SELECT DISTINCT category, organization_id 
FROM products 
WHERE category IS NOT NULL AND category != '';

UPDATE products p
JOIN categories c ON p.category = c.name AND (p.organization_id = c.organization_id OR (p.organization_id IS NULL AND c.organization_id IS NULL))
SET p.category_id = c.id
WHERE p.category IS NOT NULL AND p.category != '';

-- Create a view for backward compatibility
CREATE OR REPLACE VIEW vw_products AS
SELECT p.*, c.name AS category_name
FROM products p
LEFT JOIN categories c ON p.category_id = c.id;

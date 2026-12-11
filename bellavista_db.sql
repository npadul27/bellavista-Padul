-- Bella Vista Dining: Table Reservation & Food Ordering System
-- XAMPP / MySQL 8.x or MariaDB compatible
-- Import this file using phpMyAdmin -> Import.

CREATE DATABASE IF NOT EXISTS bellavista_db
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE bellavista_db;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS bill_splits;
DROP TABLE IF EXISTS order_item_modifiers;
DROP TABLE IF EXISTS order_items;
DROP TABLE IF EXISTS payments;
DROP TABLE IF EXISTS orders;
DROP TABLE IF EXISTS reservations;
DROP TABLE IF EXISTS menu_ingredients;
DROP TABLE IF EXISTS ingredients;
DROP TABLE IF EXISTS menu_items;
DROP TABLE IF EXISTS `tables`;
DROP TABLE IF EXISTS users;
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE users (
  user_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(120) NOT NULL,
  username VARCHAR(60) NOT NULL UNIQUE,
  email VARCHAR(150) NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin','manager','kitchen_staff') NOT NULL DEFAULT 'kitchen_staff',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE `tables` (
  table_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  table_code VARCHAR(20) NOT NULL UNIQUE,
  table_name VARCHAR(80) NOT NULL,
  category ENUM('Standard','Family','VIP') NOT NULL,
  min_capacity TINYINT UNSIGNED NOT NULL,
  base_capacity TINYINT UNSIGNED NOT NULL,
  max_capacity TINYINT UNSIGNED NOT NULL,
  reservation_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  status ENUM('Available','Reserved','Occupied','Clean-up') NOT NULL DEFAULT 'Available',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CHECK (min_capacity <= base_capacity AND base_capacity <= max_capacity)
) ENGINE=InnoDB;

CREATE TABLE menu_items (
  menu_item_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  item_name VARCHAR(120) NOT NULL,
  category ENUM('Main Courses / Specialties','Appetizers & Soups','Desserts & Drinks') NOT NULL,
  description VARCHAR(500) NULL,
  price DECIMAL(10,2) NOT NULL,
  stock_qty INT NOT NULL DEFAULT 0,
  stock_status ENUM('In Stock','Sold Out') NOT NULL DEFAULT 'In Stock',
  image_path VARCHAR(255) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CHECK (price >= 0),
  CHECK (stock_qty >= 0),
  INDEX idx_menu_category_active (category, is_active)
) ENGINE=InnoDB;

CREATE TABLE reservations (
  reservation_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reservation_code VARCHAR(30) NOT NULL UNIQUE,
  customer_name VARCHAR(120) NOT NULL,
  customer_email VARCHAR(150) NOT NULL,
  customer_phone VARCHAR(30) NOT NULL,
  guest_count TINYINT UNSIGNED NOT NULL,
  table_id INT UNSIGNED NOT NULL,
  reservation_date DATE NOT NULL,
  slot_start TIME NOT NULL,
  slot_end TIME NOT NULL,
  reservation_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  extra_guest_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  consumable_credit DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  status ENUM('Pending','Confirmed','Seated','Completed','Cancelled','No-show') NOT NULL DEFAULT 'Pending',
  cancellation_note VARCHAR(500) NULL,
  cancelled_at DATETIME NULL,
  terms_accepted_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_reservation_table FOREIGN KEY (table_id) REFERENCES `tables`(table_id),
  CHECK (guest_count > 0),
  CHECK (slot_end > slot_start),
  CHECK (reservation_fee >= 0 AND extra_guest_fee >= 0 AND consumable_credit >= 0),
  INDEX idx_reservation_date_slot (reservation_date, slot_start, status),
  INDEX idx_reservation_table_date (table_id, reservation_date, slot_start)
) ENGINE=InnoDB;

CREATE TABLE orders (
  order_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_code VARCHAR(30) NOT NULL UNIQUE,
  reservation_id BIGINT UNSIGNED NOT NULL,
  table_id INT UNSIGNED NOT NULL,
  order_status ENUM('Pending','Preparing','Served','Completed','Cancelled') NOT NULL DEFAULT 'Pending',
  food_subtotal DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  reservation_fee_total DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  consumable_credit DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  amount_due DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  special_instructions VARCHAR(500) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_order_reservation FOREIGN KEY (reservation_id) REFERENCES reservations(reservation_id),
  CONSTRAINT fk_order_table FOREIGN KEY (table_id) REFERENCES `tables`(table_id),
  INDEX idx_order_status_created (order_status, created_at)
) ENGINE=InnoDB;

CREATE TABLE order_items (
  order_item_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  menu_item_id INT UNSIGNED NULL,
  item_name_snapshot VARCHAR(120) NOT NULL,
  unit_price DECIMAL(10,2) NOT NULL,
  quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  line_total DECIMAL(10,2) NOT NULL,
  kitchen_notes VARCHAR(500) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_order_item_order FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
  CONSTRAINT fk_order_item_menu FOREIGN KEY (menu_item_id) REFERENCES menu_items(menu_item_id) ON DELETE SET NULL,
  CHECK (quantity > 0),
  INDEX idx_order_items_order (order_id)
) ENGINE=InnoDB;

-- Stores each selected custom ingredient/modifier so the kitchen can see it.
CREATE TABLE order_item_modifiers (
  modifier_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_item_id BIGINT UNSIGNED NOT NULL,
  modifier_name VARCHAR(120) NOT NULL,
  action ENUM('Add','Remove','Note') NOT NULL,
  price_adjustment DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  CONSTRAINT fk_modifier_order_item FOREIGN KEY (order_item_id) REFERENCES order_items(order_item_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE payments (
  payment_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  payment_method ENUM('Online Downpayment','Online Full Payment','Cash','Card') NOT NULL,
  payment_type ENUM('Downpayment','Full Payment','Onsite Payment','Refund') NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  payment_status ENUM('Pending','Paid','Failed','Refunded') NOT NULL DEFAULT 'Pending',
  reference_number VARCHAR(100) NULL,
  paid_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_payment_order FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
  CHECK (amount >= 0),
  INDEX idx_payment_status_created (payment_status, created_at)
) ENGINE=InnoDB;

CREATE TABLE ingredients (
  ingredient_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ingredient_name VARCHAR(120) NOT NULL UNIQUE,
  unit VARCHAR(30) NOT NULL DEFAULT 'pcs',
  stock_qty DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  reorder_level DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CHECK (stock_qty >= 0 AND reorder_level >= 0)
) ENGINE=InnoDB;

-- Optional recipe mapping for future ingredient-level stock deduction.
CREATE TABLE menu_ingredients (
  menu_item_id INT UNSIGNED NOT NULL,
  ingredient_id INT UNSIGNED NOT NULL,
  quantity_required DECIMAL(10,2) NOT NULL DEFAULT 1.00,
  PRIMARY KEY (menu_item_id, ingredient_id),
  CONSTRAINT fk_recipe_menu FOREIGN KEY (menu_item_id) REFERENCES menu_items(menu_item_id) ON DELETE CASCADE,
  CONSTRAINT fk_recipe_ingredient FOREIGN KEY (ingredient_id) REFERENCES ingredients(ingredient_id) ON DELETE CASCADE,
  CHECK (quantity_required > 0)
) ENGINE=InnoDB;

-- Supports the requested bill-splitting summary (equal, item-based, or custom amount).
CREATE TABLE bill_splits (
  bill_split_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  split_type ENUM('Equal','By Item','Custom Amount') NOT NULL,
  guest_label VARCHAR(80) NULL,
  amount DECIMAL(10,2) NOT NULL,
  notes VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_bill_split_order FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
  CHECK (amount >= 0)
) ENGINE=InnoDB;

-- Demo accounts. Passwords: admin = BellaVista@123; kitchen = Kitchen@123
INSERT INTO users (full_name, username, email, password_hash, role) VALUES
('Bella Vista Administrator', 'admin', 'admin@bellavista.local', '$2y$12$FaI94vJ4mHpN0t765KJbTuz60A6lfpdvdjKRjibIISb9ITbSwjx/2', 'admin'),
('Kitchen Staff Demo', 'kitchen', 'kitchen@bellavista.local', '$2y$12$iVaK0XurrlsOXCXco1svH.gTYhLC0bNbwKS1SR3u0LPVckxA6gXKG', 'kitchen_staff');

INSERT INTO `tables` (table_code, table_name, category, min_capacity, base_capacity, max_capacity, reservation_fee, status) VALUES
('S1','Standard Table 1','Standard',2,4,4,0.00,'Available'),
('S2','Standard Table 2','Standard',2,4,4,0.00,'Available'),
('S3','Standard Table 3','Standard',2,4,4,0.00,'Available'),
('S4','Standard Table 4','Standard',2,4,4,0.00,'Available'),
('F1','Family Table 1','Family',5,8,8,500.00,'Available'),
('F2','Family Table 2','Family',5,8,8,500.00,'Available'),
('F3','Family Table 3','Family',5,8,8,500.00,'Available'),
('VIP1','VIP Function Room 1','VIP',9,15,20,2500.00,'Available'),
('VIP2','VIP Function Room 2','VIP',9,15,20,2500.00,'Available');

-- Main-course prices are the exact prices supplied in the project instructions.
-- Prices for the remaining sample dishes are starter/demo values editable in the admin panel.
INSERT INTO menu_items (item_name, category, description, price, stock_qty, stock_status, is_active) VALUES
('Crispy Pata','Main Courses / Specialties','Crispy pork knuckle served with dipping sauce.',780.00,20,'In Stock',1),
('Beef Kare-Kare','Main Courses / Specialties','Filipino oxtail-style peanut stew.',620.00,18,'In Stock',1),
('Grilled Salmon','Main Courses / Specialties','Grilled salmon with house sides.',690.00,15,'In Stock',1),
('Caesar Salad','Appetizers & Soups','Fresh greens with Caesar dressing.',280.00,25,'In Stock',1),
('Sinigang na Hipon','Appetizers & Soups','Shrimp in a sour Filipino broth.',390.00,12,'In Stock',1),
('Mushroom Soup','Appetizers & Soups','Creamy mushroom soup.',180.00,30,'In Stock',1),
('Halo-Halo Cheesecake','Desserts & Drinks','House cheesecake with halo-halo flavors.',220.00,10,'In Stock',1),
('Fresh Fruit Shakes','Desserts & Drinks','Seasonal fruit shake.',150.00,0,'Sold Out',1),
('Iced Teas','Desserts & Drinks','Chilled house-brewed iced tea.',95.00,40,'In Stock',1);

INSERT INTO ingredients (ingredient_name, unit, stock_qty, reorder_level) VALUES
('Pork Knuckle','pcs',25,5),('Beef','kg',18,4),('Salmon Fillet','pcs',16,4),
('Romaine Lettuce','kg',8,2),('Shrimp','kg',10,2),('Mushrooms','kg',7,2),
('Cream Cheese','kg',6,1),('Seasonal Fruits','kg',0,2),('Tea Leaves','kg',5,1),
('Onion','kg',12,3),('House Sauce','bottle',20,5);

-- A sample reservation/order makes the admin and kitchen screens useful immediately.
INSERT INTO reservations
(reservation_code, customer_name, customer_email, customer_phone, guest_count, table_id, reservation_date, slot_start, slot_end, reservation_fee, extra_guest_fee, consumable_credit, status, terms_accepted_at)
VALUES
('BVD-DEMO-0001','Alex Santos','alex@example.com','09171234567',6,5,'2026-12-05','18:00:00','20:00:00',500.00,0.00,500.00,'Confirmed',NOW());

INSERT INTO orders
(order_code, reservation_id, table_id, order_status, food_subtotal, reservation_fee_total, consumable_credit, amount_due, special_instructions)
VALUES
('BVD-ORD-0001',1,5,'Pending',1010.00,500.00,500.00,1010.00,'Demo order for dashboard testing.');

INSERT INTO order_items (order_id, menu_item_id, item_name_snapshot, unit_price, quantity, line_total, kitchen_notes) VALUES
(1,2,'Beef Kare-Kare',620.00,1,620.00,'Sauce on the side.'),
(1,4,'Caesar Salad',280.00,1,280.00,'No onions.'),
(1,9,'Iced Teas',95.00,2,190.00,'Less ice.');

INSERT INTO order_item_modifiers (order_item_id, modifier_name, action, price_adjustment) VALUES
(2,'Onions','Remove',0.00),
(3,'Less ice','Note',0.00);

INSERT INTO payments (order_id, payment_method, payment_type, amount, payment_status, reference_number, paid_at) VALUES
(1,'Online Downpayment','Downpayment',300.00,'Paid','DEMO-PAY-0001',NOW());

INSERT INTO bill_splits (order_id, split_type, guest_label, amount, notes) VALUES
(1,'Equal','Guest 1',505.00,'Demo: 2-way equal split example'),
(1,'Equal','Guest 2',505.00,'Demo: 2-way equal split example');

-- Sample recipe links; these are optional and can be expanded by the admin.
INSERT INTO menu_ingredients (menu_item_id, ingredient_id, quantity_required) VALUES
(1,1,1.00),(2,2,0.50),(3,3,1.00),(4,4,0.10),(5,5,0.25),(6,6,0.15),(7,7,0.10),(8,8,0.25),(9,9,0.01);

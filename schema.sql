CREATE DATABASE IF NOT EXISTS classroom_finder
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE classroom_finder;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS equipment_logs, schedules, rooms, users;
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(120) NOT NULL,
    email VARCHAR(150) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('student_leader', 'class_officer', 'faculty', 'admin') NOT NULL,
    verification_doc_path VARCHAR(255) DEFAULT NULL,
    dpa_accepted TINYINT(1) NOT NULL DEFAULT 1,
    -- pending = waiting for the admin to review the ID/certificate; only 'verified' accounts can log in
    status ENUM('pending', 'verified', 'rejected') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Room status is NOT stored. It is calculated from `schedules` on every request.
CREATE TABLE rooms (
    id INT AUTO_INCREMENT PRIMARY KEY,
    room_code VARCHAR(30) NOT NULL UNIQUE,
    floor_number INT NOT NULL,
    category VARCHAR(40) NOT NULL,          -- group heading on the dashboard
    room_type VARCHAR(40) DEFAULT NULL,     -- e.g. Comlab, Chemistry Lab
    capacity INT DEFAULT NULL,              -- unknown for now; edit in phpMyAdmin when you have it
    sort_order INT NOT NULL DEFAULT 0
);

CREATE TABLE schedules (
    id INT AUTO_INCREMENT PRIMARY KEY,
    room_id INT NOT NULL,
    schedule_date DATE NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    title VARCHAR(150) NOT NULL,
    source_type ENUM('csv_seed', 'reservation') NOT NULL DEFAULT 'csv_seed',
    purpose ENUM('org_meeting', 'class_use') DEFAULT NULL,
    approval_doc_path VARCHAR(255) DEFAULT NULL,
    requested_by INT DEFAULT NULL,
    status ENUM('Scheduled', 'Reserved', 'Checked-In') NOT NULL DEFAULT 'Scheduled',
    INDEX idx_room_date (room_id, schedule_date),
    FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE,
    FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE equipment_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    item_name VARCHAR(100) NOT NULL,
    borrower_name VARCHAR(120) NOT NULL,
    user_id INT DEFAULT NULL,
    room_code VARCHAR(30) NOT NULL,
    quantity INT NOT NULL DEFAULT 1,
    borrowed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    returned_at TIMESTAMP NULL DEFAULT NULL,
    state ENUM('Checked-Out', 'Returned') NOT NULL DEFAULT 'Checked-Out',
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

INSERT INTO rooms (room_code, floor_number, category, room_type, sort_order) VALUES
('101', 1, 'Floor 1', NULL, 1),
('201', 2, 'Floor 2', NULL, 2),
('202', 2, 'Floor 2', NULL, 3),
('203', 2, 'Floor 2', NULL, 4),
('205', 2, 'Floor 2', 'Comlab', 5),
('207', 2, 'Floor 2', 'Comlab', 6),
('209', 2, 'Floor 2', 'Comlab', 7),
('210', 2, 'Floor 2', NULL, 8),
('212', 2, 'Floor 2', NULL, 9),
('301', 3, 'Floor 3', NULL, 10),
('305', 3, 'Floor 3', NULL, 11),
('307', 3, 'Floor 3', NULL, 12),
('308', 3, 'Floor 3', NULL, 13),
('309', 3, 'Floor 3', NULL, 14),
('310', 3, 'Floor 3', NULL, 15),
('405', 4, 'Floor 4', NULL, 16),
('404', 4, 'Chemistry Lab', 'Chemistry Lab', 17);

-- Default admin: admin@pup.edu.ph / Admin@12345  (CHANGE THIS PASSWORD after first login)
INSERT INTO users (full_name, email, password_hash, role, dpa_accepted, status) VALUES
('System Admin', 'admin@pup.edu.ph', '$2y$10$6VnNQg2dO73EG8JoundkreP2uW0hBKlqdZgYtWnPqEFpYyfPC09re', 'admin', 1, 'verified');

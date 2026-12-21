CREATE TABLE IF NOT EXISTS employee_archives (
    employee_id INT PRIMARY KEY,
    archived_by INT NOT NULL,
    archived_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS employee_deletion_requests (
    request_id INT AUTO_INCREMENT PRIMARY KEY,
    employee_id INT NOT NULL,
    employee_name VARCHAR(255) NOT NULL,
    requested_by INT NOT NULL,
    reviewer_role ENUM('HR Manager','HR Supervisor') NOT NULL,
    status ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
    pending_employee INT GENERATED ALWAYS AS (IF(status='Pending',employee_id,NULL)) STORED,
    UNIQUE KEY (pending_employee),
    requested_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    INDEX (reviewer_role,status)
) ENGINE=InnoDB;

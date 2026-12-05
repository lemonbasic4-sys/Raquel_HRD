CREATE TABLE IF NOT EXISTS annual_consolidation_access (
    employee_id INT PRIMARY KEY,
    department_id INT NOT NULL,
    job_title_id INT NOT NULL,
    FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE,
    FOREIGN KEY (department_id) REFERENCES departments(department_id),
    FOREIGN KEY (job_title_id) REFERENCES job_titles(job_title_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

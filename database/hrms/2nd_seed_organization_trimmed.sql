SET NAMES utf8mb4;
USE raquel_hrms;
SET FOREIGN_KEY_CHECKS = 0;

-- ============================================
-- Branches (151 entries)
-- ============================================
REPLACE INTO branches (branch_id, branch_name, location, is_active, created_at, updated_at) VALUES
(102, 'Raquel Pawnshop Main Office', 'RGC Building, Diversion Road, Sitio 1 Barangay Mayuwi Tayabas City', 1, NOW(), NOW());

-- ============================================
-- Rank categories used for grouped position dropdowns.
-- ============================================
REPLACE INTO rank_categories (rank_category_id, rank_name, level_order, is_active, created_at, updated_at) VALUES
(1, 'Executives', 1, 1, NOW(), NOW()),
(2, 'Management Team', 2, 1, NOW(), NOW()),
(3, 'Manager', 3, 1, NOW(), NOW()),
(4, 'Supervisor', 4, 1, NOW(), NOW()),
(5, 'R&F', 5, 1, NOW(), NOW());

-- ============================================
-- Departments for the standalone admin test database.
-- ============================================
REPLACE INTO departments (department_id, department_name, description, is_active, created_at, updated_at) VALUES
(7, 'Human Resources', 'Handles personnel management and recruitment.', 1, NOW(), NOW());

-- ============================================
-- Job Titles (Positions)
-- ============================================

REPLACE INTO job_titles (job_title_id, job_title, rank_category_id, department_id, is_active, is_head, reports_to, created_at, updated_at) VALUES
-- Human Resources (700-729)
-- HR managers report to the CEO; HR supervisors report to Manager I; HR staff
-- report to Supervisor I. Application routing resolves the active position holder.
(700, 'HR Manager I', 3, 7, 1, 1, 1100, NOW(), NOW()),
(701, 'HR Manager II', 3, 7, 1, 1, 1100, NOW(), NOW()),
(702, 'HR Manager III', 3, 7, 1, 1, 1100, NOW(), NOW()),
(703, 'HR Manager IV', 3, 7, 1, 1, 1100, NOW(), NOW()),
(704, 'HR Manager V', 3, 7, 1, 1, 1100, NOW(), NOW()),
(705, 'HR Supervisor I', 4, 7, 1, 1, 700, NOW(), NOW()),
(706, 'HR Supervisor II', 4, 7, 1, 1, 700, NOW(), NOW()),
(707, 'HR Supervisor III', 4, 7, 1, 1, 700, NOW(), NOW()),
(708, 'HR Supervisor IV', 4, 7, 1, 1, 700, NOW(), NOW()),
(709, 'HR Supervisor V', 4, 7, 1, 1, 700, NOW(), NOW()),
(710, 'HR Staff I', 5, 7, 1, 0, 705, NOW(), NOW()),
(711, 'HR Staff II', 5, 7, 1, 0, 705, NOW(), NOW()),
(712, 'HR Staff III', 5, 7, 1, 0, 705, NOW(), NOW()),
(713, 'HR Staff IV', 5, 7, 1, 0, 705, NOW(), NOW()),
(714, 'HR Staff V', 5, 7, 1, 0, 705, NOW(), NOW());

-- -- ====================================
-- 1. System Administrator (Standalone)
-- ====================================
REPLACE INTO users (user_id, employee_id, username, email, full_name, password_hash, role, branch_id, is_active, created_at) VALUES
(1, NULL, 'admin', 'admin@company.com', 'System Admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Admin', 102, 1, NOW());

SET FOREIGN_KEY_CHECKS = 1;

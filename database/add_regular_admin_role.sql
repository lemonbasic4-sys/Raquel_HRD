-- Existing Admin is the full-access Superadmin. New standalone admins use Regular Admin.
ALTER TABLE users MODIFY COLUMN role ENUM('Admin','HR Manager','HR Supervisor','HR Staff','Employee','President and CEO','Regular Admin') NOT NULL;

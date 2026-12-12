# Raquel Pawnshop Human Resource Management System: A PHP-Based Workforce Analytics and Performance Evaluation Platform

**Implementation reference • December 12, 2026 • main • 6315527aed998711d60a237fc821079d9c30b454**  
Repository https://github.com/lemonbasic4-sys/Raquel_HRD. Local HEAD matched remote HEAD. Findings are static unless otherwise identified.

## Contents

- [Business scope and architecture](#business-scope-and-architecture)
- [Roles and employee lifecycle](#roles-and-employee-lifecycle)
- [Evaluation and decision rules](#evaluation-and-decision-rules)
- [Analytics and information outputs](#analytics-and-information-outputs)
- [Deployment and evidence limits](#deployment-and-evidence-limits)
- [Implementation reference](#implementation-reference)

## Business scope and architecture

Raquel Pawnshop HR personnel maintain employee assignments, coordinate assessments and review workforce information. Employees use a separate portal for their own records and assigned evaluation work. The application combines operational record keeping with descriptive analytics and human-reviewed decision support. Centralization and repeatable calculations are implemented capabilities. Reduced administrative effort is an expected benefit requiring measurement.

Browser requests reach role-specific PHP pages on Apache. PHP loads shared access and business functions, queries MySQL/MariaDB through MySQLi and returns HTML, AJAX responses or report downloads. JavaScript and CSS implement browser interactions and responsive layouts. Shared includes allow several role directories to render a common workflow while applying account-specific permissions.

## Roles and employee lifecycle

|Actor|Responsibility and access condition|
|---|---|
|Admin|Accounts, portal access, security monitoring, audit and backups. An account controls access independently of its employee's organizational rank.|
|HR Manager|Personnel and organization administration, templates, reviews, approvals and analytics.|
|HR Supervisor|Authorized employee records, templates, supervisory reviews, analytics and approval queues.|
|HR Staff|Operational data entry and assigned HR functions. Individual grants affect personnel access.|
|Granted HR personnel|Consolidation requires an eligible individual account, active status, no hold and an active linked employee where applicable. Minimum visible rank values are 3 for Manager, 4 for Supervisor and 5 otherwise. See includes/consolidation-access.php:13–47.|
|Employee|Personal data sheet (PDS), employment, evaluations, history and settings. Classification and assignment determine which evaluation work appears.|
|Department heads and VP|Team and head-review functions use organizational assignment. Corporate manager and HR Manager are distinct concepts.|
|President/CEO|Decides promotion endorsements. Approval applies the target position.|

HR creates and updates employee records with branch, department, position and employment details. Separate Admin-managed accounts link people to portal access. The employee can submit PDS information for review. Correction requests, employee edit history, account hold and employee inactive status represent different business events. Career Movements handles transfers. Succession Planning evaluates promotion candidates and routes endorsements for a human decision.

## Evaluation and decision rules

**Initial and Final.** Nonregular evaluations use individual templates. The Initial helper starts probationary periods on the hire date and advances three calendar months, clamping the end day to the destination month's length. January 31 therefore ends April 30. OJT, trainee and project-based records use contract dates. Invalid, missing or reversed dates raise errors. Existing periods may be preserved by callers. The portal includes self-rating, package review, return, acknowledgment and historical results. A score alone does not establish regularization. See includes/initial-evaluation-period.php and employee/package-member-review.php.

**Annual.** Regular employee evaluations use Annual cycles, position templates, self and assigned peer ratings, head review and final result snapshots. Historical Quarterly results remain available. New Quarterly submission raises a domain exception at includes/quarterly-evaluations.php:655. The README attributes the change to client-confirmed policy.

```mermaid
flowchart LR
  Assignment[Employee and position] --> Template[Applicable template and cycle]
  Template --> Self[Self assessment]
  Template --> Peers[Assigned behavior raters]
  Self --> Review[Head review]
  Peers --> Review
  Review --> Result[Final snapshot]
  Result --> History[History and analysis]
```

**Annual calculation.** Each KRA contributes its percentage weight divided by 100 times the rating, rounded to two decimals before summation. Weights must sum to 10,000 hundredths of a percent. Ratings must be finite and between 1 and 4. For each behavior, average the employee's self score and the submitted peers' scores with equal weight. Average those item means and round to two decimals. Overall = round(0.80 × KRA + 0.20 × behavior, 2). With zero peers the pure calculator uses the self scores. Workflow readiness is checked separately. The adjustment path recalculates behavior from head-adjusted scores. See includes/annual-evaluations.php:595–620 and 681–682.

|Fictional component|Calculation|Result|
|---|---|---:|
|KRA A and B|60% × 3.50 + 40% × 3.00|3.30|
|Behavior A, self and peer|(4 + 3) / 2|3.50|
|Behavior B, self and peer|(3 + 3) / 2|3.00|
|Behavior mean|(3.50 + 3.00) / 2|3.25|
|Final Annual rating|0.80 × 3.30 + 0.20 × 3.25|3.29|

**Succession credential component.** Zero, one and multiple licenses earn 0, 5 and 7 points. Graduate education earns 5, college 3, otherwise 0. One award earns 2 and multiple awards earn 4. Training earns 3 at 40 hours, 2 at 16 hours, 1 for other recorded training and 0 otherwise. Recorded skills, membership or voluntary involvement together earn one point. A college graduate with one license, one award, 20 hours and involvement earns 5 + 3 + 2 + 2 + 1 = 13 of 20. A recommendation records an employee, target position, recommender and reason. CEO approval updates the position. See includes/succession-scoring.php:75–82 and includes/succession-endorsements.php:81–148.

## Analytics and information outputs

|Business question|Evidence and interpretation|Defense relevance|
|---|---|---|
|How is the workforce distributed?|Organization workforce and demographics components summarize assignments, employment status, education, gender, birthdays and separation. Counts depend on population filters.|High for main presentation and demo|
|How are evaluations progressing?|Evaluation lifecycle and history components distinguish outstanding work and recorded outcomes. An outstanding assessment has no completed score.|Critical for demo|
|How are employees performing?|Performance overview, summary and individual analysis use recorded evaluation results. Historical comparisons describe differences and do not establish causation.|Critical for main and technical defense|
|Who warrants mobility review?|Talent mobility summaries and qualification scoring support human review. A ranked candidate still requires endorsement and approval.|High for demo and technical defense|
|Is there a dedicated Reports page in the HR sidebar?|The HR Manager, HR Supervisor and HR Staff sidebars have no Reports entry. The retained Manager and Supervisor Reports pages redirect to their respective dashboards before rendering. See includes/header.php, manager/reports.php:5 and supervisor/reports.php:6.|Low, historical implementation detail|

These are descriptive and rule-based capabilities. Trained forecasting, autonomous promotion, measured prediction accuracy and causal conclusions have no established evidence here.

## Deployment and evidence limits

README.md documents Apache, PHP 8+, MySQL/MariaDB, a browser and Windows XAMPP setup. Initialization order is database/1st_schema_tables.sql, database/2nd_seed_organization.sql and database/3rd_seed_HR_accounts_.sql. The first script drops the database. Fictional test fixtures are optional. Python is documented for regenerating template test seeds.

Session and role gates, parameter binding, activity flags and audit records appear in implementation. An access check in one handler cannot establish universal CSRF protection, output encoding or permission coverage. Backup creation requires a separate restoration test. Production exposure and configuration were not verified.

TESTING_CHECKLIST.md, Evaluation_Test and scripts provide procedures and fixtures. They do not establish executed UAT, measured load capacity, ISO compliance or signed acceptance. Before claiming organizational improvements, obtain baseline process observations and comparable measurements. Before attributing formal objectives, methodology or developer motivations, obtain the approved proposal, requirements, interviews and decision records. Deployment status requires installation evidence. No application, database import or restore was run for this review.

## Implementation reference

### Feature traceability matrix

SQL references are direct textual matches to baseline tables. Shared dependencies may perform additional work. Portal directory indicates entry surface. Runtime access can be narrower.

| Feature | Module | Purpose | Authorized users or entry surface | Source files | Database tables | Implementation status | Presentation relevance |
|---|---|---|---|---|---|---|---|
| add hr manager | admin | Handle add hr manager | 'Admin' | admin/add-hr-manager.php | branches, departments, employee_contacts, employees, job_titles, rank_categories | SQL present, runtime unverified | Medium |
| add user | admin | Handle add user | 'Admin' | admin/add-user.php | departments, employees, rank_categories, users | SQL present, runtime unverified | Medium |
| audit trail | admin | Handle audit trail | 'Admin' | admin/audit-trail.php | Indirect or unresolved | Unverified | Medium |
| backup | admin | Handle backup | 'Admin' | admin/backup.php | Indirect or unresolved | Unverified | Medium |
| bootstrap hr manager | admin | Handle bootstrap hr manager | admin surface | admin/bootstrap-hr-manager.php | Indirect or unresolved | Unverified | Medium |
| config | admin | Handle config | 'Admin' | admin/config.php | system_settings | SQL present, runtime unverified | Medium |
| consolidation access | admin | Handle consolidation access | 'Admin' | admin/consolidation-access.php | Indirect or unresolved | Unverified | Medium |
| dashboard | admin | Handle dashboard | 'Admin' | admin/dashboard.php | audit_logs, branches, departments, employees, users | SQL present, runtime unverified | Medium |
| edit user | admin | Handle edit user | 'Admin' | admin/edit-user.php | employees, users | SQL present, runtime unverified | Medium |
| employee accounts | admin | Handle employee accounts | 'Admin' | admin/employee-accounts.php | branches, departments, employee_contacts, employees, users | SQL present, runtime unverified | Medium |
| employee portal user | admin | Handle employee portal user | 'Admin' | admin/employee-portal-user.php | branches, employees, users | SQL present, runtime unverified | Medium |
| export audit trail | admin | Handle export audit trail | 'Admin' | admin/export-audit-trail.php | Indirect or unresolved | Unverified | Medium |
| members | admin | Handle members | 'Admin' | admin/members.php | branches, departments, employees, users | SQL present, runtime unverified | Medium |
| notifications | admin | Handle notifications | admin surface | admin/notifications.php | Indirect or unresolved | Unverified | Medium |
| password request | admin | Handle password request | 'Admin' | admin/password-request.php | branches, departments, employees, users | SQL present, runtime unverified | Medium |
| password requests | admin | Handle password requests | 'Admin' | admin/password-requests.php | users | SQL present, runtime unverified | Medium |
| profile settings | admin | Handle profile settings | 'Admin' | admin/profile-settings.php | Indirect or unresolved | Unverified | Medium |
| staff access | admin | Handle staff access | 'Admin' | admin/staff-access.php | branches, departments, employees, users | SQL present, runtime unverified | Medium |
| users | admin | Handle users | 'Admin' | admin/users.php | branches, departments, employee_contacts, employees, rank_categories, users | SQL present, runtime unverified | Medium |
| get my performance | employee | Handle get my performance | 'Employee' | employee/ajax/get-my-performance.php | employees | SQL present, runtime unverified | Medium |
| save pds section | employee | Handle save pds section | 'Employee' | employee/ajax/save-pds-section.php | employee_addresses, employee_contacts, employee_details, employee_disclosures, employee_emergency_contacts, employee_family, employee_government_ids, employee_memberships, employee_pds_submissions, employee_recognitions, employee_skills, employees | SQL present, runtime unverified | Medium |
| annual evaluations | employee | Handle annual evaluations | employee surface | employee/annual-evaluations.php | Indirect or unresolved | Unverified | High |
| branch manager approvals | employee | Handle branch manager approvals | 'Employee' | employee/branch-manager-approvals.php | branches, career_movements, departments, employees, users | SQL present, runtime unverified | High |
| career movement request | employee | Handle career movement request | 'Employee' | employee/career-movement-request.php | branches, career_movements, departments, employees, job_titles, rank_categories, users | SQL present, runtime unverified | Medium |
| completed ratings | employee | Handle completed ratings | employee surface | employee/completed-ratings.php | Indirect or unresolved | Unverified | Medium |
| confirm rating lock | employee | Handle confirm rating lock | 'Employee' | employee/confirm-rating-lock.php | evaluations | SQL present, runtime unverified | Medium |
| create evaluation template | employee | Handle create evaluation template | employee surface | employee/create-evaluation-template.php | Indirect or unresolved | Unverified | High |
| dashboard | employee | Handle dashboard | 'Employee' | employee/dashboard.php | branches, career_movements, departments, employees, evaluation_package_members, evaluation_package_route_steps, evaluation_packages, evaluation_template_positions, evaluation_templates, evaluations, rank_categories, users | SQL present, runtime unverified | Medium |
| edit evaluation template | employee | Handle edit evaluation template | employee surface | employee/edit-evaluation-template.php | Indirect or unresolved | Unverified | High |
| evaluation consolidation | employee | Handle evaluation consolidation | 'Employee' | employee/evaluation-consolidation.php | Indirect or unresolved | Unverified | High |
| evaluation history view | employee | Handle evaluation history view | employee surface | employee/evaluation-history-view.php | departments, employees, evaluation_criteria, evaluation_dev_plans, evaluation_package_members, evaluation_package_route_steps, evaluation_packages, evaluation_scores, evaluation_templates, evaluations, probationary_evaluation_reviews, users | SQL present, runtime unverified | High |
| evaluation history | employee | Handle evaluation history | employee surface | employee/evaluation-history.php | evaluation_criteria, evaluation_package_members, evaluation_packages, evaluation_scores, evaluation_templates, evaluations, users | SQL present, runtime unverified | High |
| evaluation template archive | employee | Handle evaluation template archive | employee surface | employee/evaluation-template-archive.php | Indirect or unresolved | Unverified | High |
| evaluation templates | employee | Handle evaluation templates | employee surface | employee/evaluation-templates.php | Indirect or unresolved | Unverified | High |
| index | employee | Handle index | employee surface | employee/index.php | users | SQL present, runtime unverified | Medium |
| my employment | employee | Handle my employment | 'Employee' | employee/my-employment.php | branches, career_movements, departments, employee_addresses, employee_contacts, employee_details, employee_emergency_contacts, employee_profile_correction_requests, employees, rank_categories, users | SQL present, runtime unverified | Medium |
| my pds | employee | Handle my pds | 'Employee' | employee/my-pds.php | Indirect or unresolved | Unverified | Medium |
| my performance | employee | Handle my performance | 'Employee' | employee/my-performance.php | branches, departments, employees, rank_categories | SQL present, runtime unverified | Medium |
| notifications | employee | Handle notifications | employee surface | employee/notifications.php | Indirect or unresolved | Unverified | Medium |
| package member review | employee | Handle package member review | employee surface | employee/package-member-review.php | employees, evaluation_criteria, evaluation_dev_plans, evaluation_package_audit, evaluation_package_members, evaluation_package_route_steps, evaluation_packages, evaluation_scores, evaluation_templates, evaluations, probationary_evaluation_reviews, users | SQL present, runtime unverified | Medium |
| package member view | employee | Handle package member view | employee surface | employee/package-member-view.php | departments, employees, evaluation_criteria, evaluation_dev_plans, evaluation_package_members, evaluation_package_route_steps, evaluation_packages, evaluation_scores, evaluation_templates, evaluations, probationary_evaluation_reviews, users | SQL present, runtime unverified | Medium |
| pds wizard | employee | Handle pds wizard | 'Employee' | employee/pds-wizard.php | branches, employee_addresses, employee_contacts, employee_details, employee_disclosures, employee_emergency_contacts, employee_family, employee_government_ids, employees | SQL present, runtime unverified | Medium |
| performance evaluation | employee | Handle performance evaluation | 'Employee', 'President and CEO' | employee/performance-evaluation.php | Indirect or unresolved | Unverified | High |
| probationary acknowledgment | employee | Handle probationary acknowledgment | 'Employee' | employee/probationary-acknowledgment.php | Indirect or unresolved | Unverified | Medium |
| probationary evaluation history | employee | Handle probationary evaluation history | employee surface | employee/probationary-evaluation-history.php | departments, employees, evaluation_package_members, evaluation_package_route_steps, evaluation_packages, evaluation_templates, evaluations, users | SQL present, runtime unverified | High |
| profile settings | employee | Handle profile settings | 'Employee' | employee/profile-settings.php | users | SQL present, runtime unverified | Medium |
| quarterly evaluations | employee | Handle quarterly evaluations | employee surface | employee/quarterly-evaluations.php | Indirect or unresolved | Unverified | High |
| self rating | employee | Handle self rating | 'Employee' | employee/self-rating.php | branches, departments, employees, evaluation_criteria, evaluation_dev_plans, evaluation_scores, evaluation_template_positions, evaluation_templates, evaluations, users | SQL present, runtime unverified | Medium |
| succession candidate | employee | Handle succession candidate | employee surface | employee/succession-candidate.php | Indirect or unresolved | Unverified | High |
| succession planning | employee | Handle succession planning | 'Employee', 'President and CEO' | employee/succession-planning.php | Indirect or unresolved | Unverified | High |
| team evaluation history | employee | Handle team evaluation history | employee surface | employee/team-evaluation-history.php | departments, employees, evaluation_criteria, evaluation_package_members, evaluation_package_route_steps, evaluation_packages, evaluation_scores, evaluation_templates, evaluations, users | SQL present, runtime unverified | High |
| team evaluation packages | employee | Handle team evaluation packages | employee surface | employee/team-evaluation-packages.php | branches, departments, employees, evaluation_criteria, evaluation_dev_plans, evaluation_package_audit, evaluation_package_members, evaluation_package_route_steps, evaluation_packages, evaluation_scores, evaluation_templates, evaluations, probationary_evaluation_reviews, regularization_requests, users | SQL present, runtime unverified | High |
| team list | employee | Handle team list | 'Employee' | employee/team-list.php | branches, departments, employee_contacts, employees, evaluations, rank_categories, users | SQL present, runtime unverified | Medium |
| view evaluation template | employee | Handle view evaluation template | employee surface | employee/view-evaluation-template.php | Indirect or unresolved | Unverified | High |
| add employee | manager | Handle add employee | 'HR Manager', 'HR Supervisor', 'HR Staff' | manager/add-employee.php | branches, departments, employee_addresses, employee_children, employee_contacts, employee_details, employee_disclosures, employee_education, employee_eligibility, employee_emergency_contacts, employee_family, employee_government_ids, employee_liabilities, employee_memberships, employee_personal_properties, employee_real_properties, employee_recognitions, employee_references, employee_siblings, employee_skills, employee_trainings, employee_work_experience, employees, job_titles, rank_categories, users | SQL present, runtime unverified | Medium |
| generate report | manager | Handle generate report | 'HR Manager' | manager/ajax/generate-report.php | branches, departments, employee_contacts, employees, evaluation_templates, evaluations, users | Retained handler referenced by disabled Manager Reports page, direct execution unverified | Low |
| get distribution list | manager | Handle get distribution list | 'HR Manager' | manager/ajax/get-distribution-list.php | branches, employees, evaluations | SQL present, runtime unverified | Medium |
| get movement analytics | manager | Handle get movement analytics | 'HR Manager' | manager/ajax/get-movement-analytics.php | career_movements, employees, users | SQL present, runtime unverified | High |
| get succession candidates | manager | Handle get succession candidates | 'HR Manager', 'HR Supervisor', 'Employee', 'President and CEO' | manager/ajax/get-succession-candidates.php | branches, departments, employee_education, employee_eligibility, employee_recognitions, employees, evaluations, job_titles, rank_categories, succession_endorsements, users | SQL present, runtime unverified | High |
| get succession evidence | manager | Handle get succession evidence | 'HR Manager', 'HR Supervisor', 'Employee', 'President and CEO' | manager/ajax/get-succession-evidence.php | career_movements, employee_disclosures, employee_education, employee_eligibility, employee_memberships, employee_recognitions, employee_skills, employee_trainings, employee_voluntary_work, employee_work_experience, employees, evaluations, job_titles, succession_endorsements | SQL present, runtime unverified | High |
| get top performers | manager | Handle get top performers | 'HR Manager' | manager/ajax/get-top-performers.php | departments, employees, evaluations | SQL present, runtime unverified | Medium |
| preview csv | manager | Handle preview csv | 'HR Manager', 'HR Supervisor', 'HR Staff' | manager/ajax/preview-csv.php | branches, departments, employees | SQL present, runtime unverified | Medium |
| save career growth | manager | Handle save career growth | 'HR Manager' | manager/ajax/save-career-growth.php | employees, evaluations | SQL present, runtime unverified | Medium |
| save dev plan | manager | Handle save dev plan | 'HR Manager' | manager/ajax/save-dev-plan.php | employees, evaluation_dev_plans, evaluations | SQL present, runtime unverified | Medium |
| save rating | manager | Handle save rating | 'HR Manager' | manager/ajax/save-rating.php | employees, evaluation_criteria, evaluation_scores, evaluations, users | SQL present, runtime unverified | Medium |
| analytics | manager | Handle analytics | 'HR Manager' | manager/analytics.php | branches, departments, employees, evaluations, users | SQL present, runtime unverified | High |
| annual cycles | manager | Handle annual cycles | 'HR Manager' | manager/annual-cycles.php | Indirect or unresolved | Unverified | Medium |
| annual evaluations | manager | Handle annual evaluations | 'HR Manager' | manager/annual-evaluations.php | Indirect or unresolved | Unverified | High |
| audit trail | manager | Handle audit trail | 'HR Manager' | manager/audit-trail.php | Indirect or unresolved | Unverified | Medium |
| branches | manager | Handle branches | 'HR Manager' | manager/branches.php | branches, employees, users | SQL present, runtime unverified | Medium |
| career movements | manager | Handle career movements | 'HR Manager' | manager/career-movements.php | branches, career_movements, departments, employees, users | SQL present, runtime unverified | Medium |
| career progression | manager | Handle career progression | 'HR Manager' | manager/career-progression.php | branches, career_movements, departments, employees, evaluations, rank_categories, users | SQL present, runtime unverified | Medium |
| correction request | manager | Handle correction request | $correction_view_role | manager/correction-request.php | branches, departments, employee_profile_correction_requests, employees | SQL present, runtime unverified | Medium |
| create template | manager | Handle create template | 'HR Manager', 'HR Supervisor', 'Employee', 'President and CEO' | manager/create-template.php | departments, evaluation_criteria, evaluation_templates, job_titles, users | SQL present, runtime unverified | Medium |
| dashboard | manager | Handle dashboard | 'HR Manager' | manager/dashboard.php | branches, departments, employees, evaluations, users | SQL present, runtime unverified | Medium |
| departments | manager | Handle departments | 'HR Manager' | manager/departments.php | departments, employees, job_titles, users | SQL present, runtime unverified | Medium |
| download sample | manager | Handle download sample | 'HR Manager', 'HR Supervisor' | manager/download-sample.php | Indirect or unresolved | Unverified | Medium |
| edit employee | manager | Handle edit employee | 'HR Manager', 'HR Supervisor' | manager/edit-employee.php | branches, departments, employee_addresses, employee_children, employee_contacts, employee_details, employee_disclosures, employee_education, employee_eligibility, employee_emergency_contacts, employee_family, employee_government_ids, employee_liabilities, employee_memberships, employee_personal_properties, employee_real_properties, employee_recognitions, employee_references, employee_siblings, employee_skills, employee_trainings, employee_voluntary_work, employee_work_experience, employees, job_titles, users | SQL present, runtime unverified | Medium |
| edit template | manager | Handle edit template | 'HR Manager', 'HR Supervisor', 'HR Staff', 'Employee', 'President and CEO' | manager/edit-template.php | departments, evaluation_criteria, evaluation_templates, evaluations, job_titles | SQL present, runtime unverified | Medium |
| employees | manager | Handle employees | 'HR Manager', 'HR Supervisor' | manager/employees.php | branches, departments, employees, evaluations, job_titles, rank_categories, users | SQL present, runtime unverified | Medium |
| evaluation consolidation | manager | Handle evaluation consolidation | 'HR Manager' | manager/evaluation-consolidation.php | Indirect or unresolved | Unverified | High |
| evaluation flow | manager | Handle evaluation flow | 'HR Manager' | manager/evaluation-flow.php | departments, job_titles, rank_categories | SQL present, runtime unverified | High |
| evaluation history | manager | Handle evaluation history | 'HR Manager' | manager/evaluation-history.php | Indirect or unresolved | Unverified | High |
| export report | manager | Handle export report | 'HR Manager' | manager/export-report.php | branches, departments, employee_contacts, employees, evaluation_templates, evaluations, users | Retained handler referenced by disabled Manager Reports page, direct execution unverified | Low |
| historical import history | manager | Handle historical import history | 'HR Manager' | manager/historical-import-history.php | employees, evaluations, users | SQL present, runtime unverified | Medium |
| historical import | manager | Handle historical import | manager surface | manager/historical-import.php | evaluation_templates, evaluations, users | SQL present, runtime unverified | Medium |
| notifications | manager | Handle notifications | manager surface | manager/notifications.php | notifications | SQL present, runtime unverified | Medium |
| operation management | manager | Handle operation management | 'HR Manager' | manager/operation-management.php | branches, employees, job_titles | SQL present, runtime unverified | Medium |
| pds submissions | manager | Handle pds submissions | 'HR Manager' | manager/pds-submissions.php | branches, departments, employee_pds_submissions, employees, users | SQL present, runtime unverified | Medium |
| pending approvals | manager | Handle pending approvals | 'HR Manager' | manager/pending-approvals.php | audit_logs, branches, departments, employee_change_requests, employees, evaluation_criteria, evaluation_dev_plans, evaluation_scores, evaluation_templates, evaluations, regularization_requests, users | SQL present, runtime unverified | High |
| positions | manager | Handle positions | 'HR Manager' | manager/positions.php | departments, employees, job_titles, rank_categories | SQL present, runtime unverified | Medium |
| print evaluation | manager | Handle print evaluation | 'HR Manager', 'HR Supervisor', 'HR Staff' | manager/print-evaluation.php | departments, employees, evaluation_criteria, evaluation_dev_plans, evaluation_package_members, evaluation_package_route_steps, evaluation_packages, evaluation_scores, evaluation_templates, evaluations, probationary_evaluation_reviews, users | SQL present, runtime unverified | High |
| print organization | manager | Handle print organization | 'HR Manager' | manager/print-organization.php | branches, employees | SQL present, runtime unverified | Medium |
| profile settings | manager | Handle profile settings | 'HR Manager' | manager/profile-settings.php | Indirect or unresolved | Unverified | Medium |
| reports | manager | Redirect to dashboard | 'HR Manager' | manager/reports.php | branches, departments | Disabled page | Low |
| review pds | manager | Handle review pds | 'HR Manager' | manager/review-pds.php | branches, departments, employee_addresses, employee_contacts, employee_details, employee_disclosures, employee_emergency_contacts, employee_government_ids, employee_pds_submissions, employees, users | SQL present, runtime unverified | Medium |
| sample hr employees | manager | Handle sample hr employees | manager surface | manager/sample-hr-employees.php | Indirect or unresolved | Unverified | Medium |
| succession candidate | manager | Handle succession candidate | 'HR Manager', 'HR Supervisor', 'Employee', 'President and CEO' | manager/succession-candidate.php | departments, job_titles, succession_endorsements | SQL present, runtime unverified | High |
| succession planning | manager | Handle succession planning | 'HR Manager', 'HR Supervisor' | manager/succession-planning.php | branches, departments, employees, evaluations, rank_categories, users | SQL present, runtime unverified | High |
| template archive | manager | Handle template archive | 'HR Manager', 'HR Supervisor', 'HR Staff', 'Employee', 'President and CEO' | manager/template-archive.php | employees, evaluation_criteria, evaluation_scores, evaluation_templates, evaluations, users | SQL present, runtime unverified | Medium |
| templates | manager | Handle templates | 'HR Manager', 'HR Supervisor', 'HR Staff', 'Employee', 'President and CEO' | manager/templates.php | departments, employees, evaluation_criteria, evaluation_template_positions, evaluation_templates, evaluations, job_titles, users | SQL present, runtime unverified | Medium |
| view employee | manager | Handle view employee | 'HR Manager', 'HR Supervisor', 'System Administrator' | manager/view-employee.php | branches, career_movements, departments, employee_addresses, employee_children, employee_contacts, employee_details, employee_disclosures, employee_education, employee_eligibility, employee_emergency_contacts, employee_family, employee_government_ids, employee_liabilities, employee_memberships, employee_personal_properties, employee_real_properties, employee_recognitions, employee_references, employee_siblings, employee_skills, employee_trainings, employee_voluntary_work, employee_work_experience, employees, rank_categories, users | SQL present, runtime unverified | Medium |
| view template | manager | Handle view template | manager surface | manager/view-template.php | Indirect or unresolved | Unverified | Medium |
| add employee | staff | Handle add employee | staff surface | staff/add-employee.php | Indirect or unresolved | Unverified | Medium |
| search employees handler | staff | Handle search employees handler | 'HR Staff' | staff/ajax/search-employees-handler.php | branches, departments, employees, users | SQL present, runtime unverified | Medium |
| annual evaluations | staff | Handle annual evaluations | 'HR Staff' | staff/annual-evaluations.php | Indirect or unresolved | Unverified | High |
| audit trail | staff | Handle audit trail | 'HR Staff' | staff/audit-trail.php | Indirect or unresolved | Unverified | Medium |
| branches | staff | Handle branches | 'HR Staff' | staff/branches.php | branches, departments, employees, users | SQL present, runtime unverified | Medium |
| correction request | staff | Handle correction request | staff surface | staff/correction-request.php | Indirect or unresolved | Unverified | Medium |
| dashboard | staff | Handle dashboard | 'HR Staff' | staff/dashboard.php | employee_change_requests, employees, evaluation_packages, evaluation_templates, evaluations, notifications, users | SQL present, runtime unverified | Medium |
| edit employee | staff | Handle edit employee | 'HR Staff' | staff/edit-employee.php | branches, departments, employee_addresses, employee_change_requests, employee_children, employee_contacts, employee_details, employee_disclosures, employee_education, employee_eligibility, employee_emergency_contacts, employee_family, employee_government_ids, employee_liabilities, employee_memberships, employee_personal_properties, employee_real_properties, employee_recognitions, employee_references, employee_siblings, employee_skills, employee_trainings, employee_voluntary_work, employee_work_experience, employees, job_titles, users | SQL present, runtime unverified | Medium |
| employees | staff | Handle employees | 'HR Staff' | staff/employees.php | branches, departments, employee_change_requests, employees, job_titles, rank_categories, users | SQL present, runtime unverified | Medium |
| evaluation consolidation | staff | Handle evaluation consolidation | 'HR Staff' | staff/evaluation-consolidation.php | Indirect or unresolved | Unverified | High |
| evaluation history | staff | Handle evaluation history | 'HR Staff' | staff/evaluation-history.php | departments, employees, evaluation_criteria, evaluation_package_members, evaluation_packages, evaluation_scores, evaluation_templates, evaluations, users | SQL present, runtime unverified | High |
| get criteria | staff | Handle get criteria | 'HR Staff' | staff/get-criteria.php | departments, employees, evaluation_criteria, evaluation_template_positions, evaluation_templates | SQL present, runtime unverified | Medium |
| notifications | staff | Handle notifications | staff surface | staff/notifications.php | Indirect or unresolved | Unverified | Medium |
| package tracker | staff | Handle package tracker | 'HR Staff' | staff/package-tracker.php | departments, employees, evaluation_package_members, evaluation_package_route_steps, evaluation_packages, evaluation_templates, users | SQL present, runtime unverified | Medium |
| performance evaluation | staff | Handle performance evaluation | 'HR Staff' | staff/performance-evaluation.php | Indirect or unresolved | Unverified | High |
| profile settings | staff | Handle profile settings | 'HR Staff' | staff/profile-settings.php | Indirect or unresolved | Unverified | Medium |
| quarterly evaluations | staff | Handle quarterly evaluations | 'HR Staff' | staff/quarterly-evaluations.php | Indirect or unresolved | Unverified | High |
| search employees | staff | Handle search employees | staff surface | staff/search-employees.php | Indirect or unresolved | Unverified | Medium |
| templates | staff | Handle templates | 'HR Staff' | staff/templates.php | evaluation_criteria, evaluation_template_positions, evaluation_templates, job_titles, users | SQL present, runtime unverified | Medium |
| view employee | staff | Handle view employee | 'HR Staff' | staff/view-employee.php | branches, career_movements, departments, employee_addresses, employee_children, employee_contacts, employee_details, employee_disclosures, employee_education, employee_eligibility, employee_emergency_contacts, employee_family, employee_government_ids, employee_liabilities, employee_memberships, employee_personal_properties, employee_real_properties, employee_recognitions, employee_references, employee_siblings, employee_skills, employee_trainings, employee_voluntary_work, employee_work_experience, employees, evaluations, rank_categories, users | SQL present, runtime unverified | Medium |
| view template | staff | Handle view template | 'HR Manager', 'HR Supervisor', 'HR Staff', 'Employee', 'President and CEO' | staff/view-template.php | departments, evaluation_criteria, evaluation_templates, job_titles, users | SQL present, runtime unverified | Medium |
| add employee | supervisor | Handle add employee | supervisor surface | supervisor/add-employee.php | Indirect or unresolved | Unverified | Medium |
| save career growth | supervisor | Handle save career growth | 'HR Supervisor' | supervisor/ajax/save-career-growth.php | employees, evaluations | SQL present, runtime unverified | Medium |
| save dev plan | supervisor | Handle save dev plan | 'HR Supervisor' | supervisor/ajax/save-dev-plan.php | employees, evaluation_dev_plans, evaluations | SQL present, runtime unverified | Medium |
| save pending rating | supervisor | Handle save pending rating | 'HR Supervisor' | supervisor/ajax/save-pending-rating.php | employees, evaluation_criteria, evaluation_scores, evaluations | SQL present, runtime unverified | Medium |
| save rating | supervisor | Handle save rating | 'HR Supervisor' | supervisor/ajax/save-rating.php | employees, evaluation_scores, evaluations, users | SQL present, runtime unverified | Medium |
| analytics | supervisor | Handle analytics | 'HR Supervisor' | supervisor/analytics.php | branches, departments, employees, evaluations, users | SQL present, runtime unverified | High |
| annual evaluations | supervisor | Handle annual evaluations | 'HR Supervisor' | supervisor/annual-evaluations.php | Indirect or unresolved | Unverified | High |
| audit trail | supervisor | Handle audit trail | 'HR Supervisor' | supervisor/audit-trail.php | Indirect or unresolved | Unverified | Medium |
| branches | supervisor | Handle branches | 'HR Supervisor' | supervisor/branches.php | branches, employees, users | SQL present, runtime unverified | Medium |
| career movements | supervisor | Handle career movements | 'HR Supervisor' | supervisor/career-movements.php | branches, career_movements, departments, employees, job_titles, rank_categories, users | SQL present, runtime unverified | Medium |
| career progression | supervisor | Handle career progression | 'HR Supervisor' | supervisor/career-progression.php | branches, career_movements, departments, employees, evaluations, rank_categories, users | SQL present, runtime unverified | Medium |
| dashboard | supervisor | Handle dashboard | 'HR Supervisor' | supervisor/dashboard.php | branches, career_movements, departments, employees, evaluation_package_members, evaluation_package_route_steps, evaluation_packages, evaluation_templates, evaluations, users | SQL present, runtime unverified | Medium |
| departments | supervisor | Handle departments | 'HR Supervisor' | supervisor/departments.php | departments, employees, job_titles, users | SQL present, runtime unverified | Medium |
| edit employee | supervisor | Handle edit employee | 'HR Supervisor' | supervisor/edit-employee.php | branches, departments, employee_addresses, employee_children, employee_contacts, employee_details, employee_disclosures, employee_education, employee_eligibility, employee_emergency_contacts, employee_family, employee_government_ids, employee_liabilities, employee_memberships, employee_personal_properties, employee_real_properties, employee_recognitions, employee_references, employee_siblings, employee_skills, employee_trainings, employee_voluntary_work, employee_work_experience, employees, job_titles, users | SQL present, runtime unverified | Medium |
| employees | supervisor | Handle employees | 'HR Supervisor' | supervisor/employees.php | branches, departments, employees, job_titles, rank_categories, users | SQL present, runtime unverified | Medium |
| evaluation consolidation | supervisor | Handle evaluation consolidation | 'HR Supervisor' | supervisor/evaluation-consolidation.php | Indirect or unresolved | Unverified | High |
| evaluation history | supervisor | Handle evaluation history | 'HR Supervisor' | supervisor/evaluation-history.php | Indirect or unresolved | Unverified | High |
| export roster | supervisor | Handle export roster | 'HR Supervisor' | supervisor/export-roster.php | branches, departments, employees, users | SQL present, runtime unverified | Medium |
| historical import | supervisor | Handle historical import | supervisor surface | supervisor/historical-import.php | evaluation_templates, evaluations, users | SQL present, runtime unverified | Medium |
| notifications | supervisor | Handle notifications | supervisor surface | supervisor/notifications.php | Indirect or unresolved | Unverified | Medium |
| pending evaluation row | supervisor | Handle pending evaluation row | supervisor surface | supervisor/partials/pending-evaluation-row.php | Indirect or unresolved | Unverified | High |
| pending endorsements | supervisor | Handle pending endorsements | 'HR Supervisor' | supervisor/pending-endorsements.php | audit_logs, branches, departments, employees, evaluation_criteria, evaluation_dev_plans, evaluation_scores, evaluation_templates, evaluations, users | SQL present, runtime unverified | Medium |
| positions | supervisor | Handle positions | 'HR Supervisor' | supervisor/positions.php | departments, employees, job_titles, rank_categories | SQL present, runtime unverified | Medium |
| profile settings | supervisor | Handle profile settings | 'HR Supervisor' | supervisor/profile-settings.php | Indirect or unresolved | Unverified | Medium |
| reports | supervisor | Redirect to dashboard | 'HR Supervisor' | supervisor/reports.php | branches, departments, employee_contacts, employees, evaluation_templates, evaluations, users | Disabled page | Low |
| succession candidate | supervisor | Handle succession candidate | supervisor surface | supervisor/succession-candidate.php | Indirect or unresolved | Unverified | High |
| succession planning | supervisor | Handle succession planning | supervisor surface | supervisor/succession-planning.php | Indirect or unresolved | Unverified | High |
| templates | supervisor | Handle templates | 'HR Supervisor' | supervisor/templates.php | Indirect or unresolved | Unverified | Medium |
| view employee | supervisor | Handle view employee | 'HR Supervisor' | supervisor/view-employee.php | branches, career_movements, departments, employee_addresses, employee_children, employee_contacts, employee_details, employee_disclosures, employee_education, employee_eligibility, employee_emergency_contacts, employee_family, employee_government_ids, employee_liabilities, employee_memberships, employee_personal_properties, employee_real_properties, employee_recognitions, employee_references, employee_siblings, employee_skills, employee_trainings, employee_voluntary_work, employee_work_experience, employees, evaluations, rank_categories, users | SQL present, runtime unverified | Medium |

### Shared processing index

- includes/admin-access-navigation.php
- includes/admin-notifications-view.php ? updateSelection L132
- includes/ajax/check-evaluation-status.php
- includes/ajax/get-unread-notifications.php
- includes/ajax/mark-notifications-read.php
- includes/ajax/notification-action.php
- includes/ajax/run-scheduled-backup.php
- includes/ajax/save-backup-schedule.php ? compute_next_run L27
- includes/ajax/system-backup.php
- includes/analytics-employee-movements.php
- includes/analytics-evaluation-lifecycle.php
- includes/analytics-organization-status.php
- includes/analytics-organization-workforce.php ? summarizeGenders L145, showEmployees L154, renderDepartments L177
- includes/analytics-performance-overview-cards.php
- includes/analytics-performance-overview-data.php
- includes/analytics-performance-summary.php
- includes/analytics-talent-mobility-data.php
- includes/analytics-talent-mobility-summary.php
- includes/annual-cycle-start-panel.php
- includes/annual-evaluation-page.php ? annualEffectiveRating L1321, updateAnnualProgress L1326, annualReadPlans L1357, annualValidatePlanFields L1362, annualUpdatePlanLayout L1369, annualAddPlanRow L1377, annualRenderPlanSummary L1397, saveAnnualRatingDraft L1417, restoreAnnualRatingDraft L1424, formatAnnualRatingDecimal L1454, renderAnnualRatingPreview L1492, renderAnnualRatingTables L1498, updateAnnualProposedResult L1577, filterAnnualRoster L1606
- includes/annual-evaluations.php ? annualCoreValues L4, annualQuery L18, annualValidateTemplateKras L33, ensureAnnualEvaluationSchema L49, annualUsesPeerWorkflow L125, annualActor L131, annualIsPresidentActor L143, annualIsHrDepartment L151, annualIsApDepartment L156, annualIsAuditDepartment L161, annualUsesDepartmentCycle L166, annualUsesManagedCycle L174, annualCanOwnCycle L179, annualCycleOwnerName L188, annualCanViewCycleSetup L198, annualPresidentApPreviewDepartmentId L211, annualPresidentAuditPreviewDepartmentId L230, annualExternalPreviewDepartments L248, annualPortal L263, annualUrl L268, annualCanRate L286, annualMember L292, annualRosterEligibilitySql L312, annualExpectedPeers L318, annualCycleRosterPreview L328, annualCyclePositionReadinessRows L395, annualApCycleReadyToStart L433, annualSyncApCycleReadinessNotification L448, annualStartCycle L467, annualCancelCycle L472, annualCycleForSelfRating L490, annualSyncApCycleRoster L514, annualAssertSnapshotActive L544, annualCanFinalize L556, annualCanRateBeforeSelf L566, annualCanSeeNames L572, annualValidateScores L578, annualCalculate L596, annualKraRows L623, annualPeers L635, annualVisiblePeerNotes L649, annualCandidate L665, annualApplyCoreAdjustments L672, annualReviewToken L687, annualRegisterSubmission L695, annualReturnEvaluation L800, annualNotifyCycleRaters L823, annualNotifyEmployee L849, annualNotifyHrOfApprovedResult L861, annualNotifyHeads L881, annualSubmitPeers L893, annualApproveKra L964, annualResolveReviewOverrides L988, annualResolveBehaviorJustifications L1006, annualSaveBehaviorScoreJustifications L1026, annualReviewAndRate L1053, annualValidateDevelopmentPlans L1103, annualRefreshApprovedResult L1123, annualRejectCycle L1162, annualUpdateCycleCompletion L1213, annualApplyKraRatings L1293, annualFinalize L1310, annualPresidentAgree L1360, annualPresidentFinalize L1446, annualPendingReviewCount L1475, annualPendingCount L1491
- includes/annual-result-cards.php
- includes/annual-template-controls.php
- includes/audit-trail-monitor.php ? auditCount L156, selectAuditRow L373
- includes/auto-backup-check.php ? ab_get_setting L17, ab_set_setting L31, ab_normalize_time L49, ab_next_run L54, ab_run_due_backup L96
- includes/backup-engine.php ? backup_get_type_meta L6, backup_create_database_snapshot L35, backup_cleanup_old_files L114, backup_generate_php_full L135, backup_generate_php_schema L148, backup_generate_php_data L160, backup_php_header L172, backup_get_tables L178, backup_php_table_schema L193, backup_php_table_data L208
- includes/consolidation-access.php ? consolidationPositionGroup L8, consolidationMinVisibleRank L13, consolidationScopeDescription L22, consolidationGrant L27, consolidationVisibleRoster L47, consolidationBehaviorCriteriaMap L70, consolidationFetchEvaluations L91, consolidationFetchPeerSubmissionsGiven L298
- includes/demographics-birthdays.php
- includes/demographics-civil-hover.php
- includes/demographics-education-data.php
- includes/demographics-education-directory.php
- includes/demographics-gender-by-department.php
- includes/demographics-separation-analytics.php
- includes/demographics-workforce-insights.php
- includes/employee-edit-history-card.php
- includes/employee-form-steps.php ? appendJobTitleOption L1358, appendGroupLabel L1372, updateJobTitles L1381
- includes/employee-password-recovery.php ? ensureEmployeeRecoverySchema L2, submitEmployeeRecovery L16, reviewEmployeeRecovery L49
- includes/employee-performance-analysis.php ? finalizedPerformanceSql L6, performanceReportStatusSql L38, performanceReportDateSql L43, employeePerformanceChange L48, employeePerformanceCriterionKey L55, employeePerformanceHistory L63
- includes/evaluation-consolidation-page.php
- includes/footer.php ? centerPhoto L418, initSidebarTooltips L448, activateTooltips L449
- includes/functions.php ? generateCsrfToken L23, csrfField L35, verifyCsrfToken L46, e L99, getGreeting L120, getEmployeeAvatar L185, getUserAvatar L221, getEmployeeDisplayId L241, createNotification L272, refreshProbationaryReviewNotification L333, managerNotificationSchemaAvailable L356, ensureManagerNotificationSchema L366, managerNotificationCategory L391, managerNotificationNeedsAction L405, countManagerPendingApprovals L416, supervisorNotificationCategory L440, supervisorNotificationNeedsAction L453, ensureSupervisorNotificationSchema L464, staffNotificationCategory L482, staffNotificationNeedsAction L494, ensureStaffNotificationSchema L503, employeeNotificationCategory L521, employeeNotificationNeedsAction L535, ensureEmployeeNotificationSchema L545, adminNotificationCategory L563, adminNotificationNeedsAction L579, ensureAdminNotificationSchema L587, notifyOtherAdmins L609, notifyHrStaffOfTemplateChange L621, notifyHrStaffOfPackageProgress L646, ensureNotificationReminderDeliverySchema L667, createProbationReminderOnce L682, sendStaffProbationReminders L706, sendEmployeeProbationReminder L743, sendSupervisorProbationReminders L784, notifyHrSupervisorOfEmployeeRecordChange L833, ensureUserAccountSecuritySchema L852, ensureSidebarCollapsePreferenceSchema L892, getPreferredLinkedUserId L927, ensureAuditTrailSchema L998, logAudit L1032, logLoginAudit L1083, auditModuleForEntity L1123, getUnreadNotificationCount L1145, getRecentNotifications L1186, normalizeQuarterlyReviewNotification L1229, notificationRouteRepairDuplicateFilterSql L1241, getNotifIconInfo L1259, timeAgoFormat L1313, formatDate L1333, formatDateTime L1352, getPerformanceBadgeClass L1371, getStatusBadgeClass L1422, getPerformanceLevel L1487, getPerformanceLevelColor L1515, getPerformanceLevelBadgeClass L1529, calculateEvalTotal L1558, redirectWith L1571, getCareerProgressionMovementColumns L1586, ensureCareerProgressionMovements L1605, ensureEmployeeProfileCorrectionRequests L1760, ensureEmployeeChangeRequests L1786, applyEmployeeChangeRequest L1822, resolveRoleFromJobTitle L1995, executeCareerMovementApplication L2021, applyDueCareerProgressionMovements L2264, renderFlashPopup L2300, displayFlashMessage L2352, getSetting L2377, updateSetting L2402, checkEmployeePortalCredentials L2418, checkLoginBruteForce L2481, registerLoginAttempt L2533, clearLoginAttempts L2554, ensureEmployeesReportsTo L2575, getEmployeeSubordinates L2605, hasEmployeeSubordinates L2694, isBranchLeaderless L2746, hasSupervisorPrivileges L2782, getEmployeeNameById L2823, getEvaluationsTableColumns L2850, getTableColumns L2867, getEvaluationCriteriaTableColumns L2892, evaluationsStatusSupports L2911, ensureHistoricalImportSchema L2939, ensureEvaluationWorkflowSchema L3003, ensure360DegreeEvaluationColumns L3172, ensureOrganizationEvaluationPackageSchema L3184, ensureProbationaryEvaluationSchema L3431, hasApprovedInitialProbationaryEvaluation L3494, applyProbationaryEvaluationOutcome L3507, clearRegularizedEmployeeEligibility L3590, applyDueStaffRegularizations L3606, notifyHRPersonnelOfCompletedProbationaryEvaluation L3635, notifyDepartmentManagersOfProbationaryOutcome L3696, notifyHrManagersOfStaffProbationaryApproval L3747, ensureHierarchicalEvaluationSchema L3787, isPresidentUserAccount L3833, getEvaluationTemplateCreatorContext L3853, getEvaluationTemplateCreatorPositionIds L3902, canViewEvaluationTemplates L3932, isEvaluationTemplateOwner L3943, canManageEvaluationTemplate L3956, sharedManagerFormPositions L4002, getEvaluationTemplateTargetPositions L4010, getProbationaryTemplateTargetPositions L4035, probationaryTemplateLegacyRankSql L4052, getEvaluationTemplateTargetPositionIds L4066, getAllowedEvaluationTypesForEmploymentStatus L4086, saveEvaluationTemplateTargetPositionIds L4094, evaluationBehaviorFrameworkMatchesExisting L4116, positionReportsToWouldCreateCycle L4166, isHumanResourcesPackageDepartment L4186, getOrganizationPackageConsolidator L4198, hasOrganizationPackageRankReviewer L4223, isOrganizationPackageGroupRoutedDepartment L4242, appendOrganizationGovernanceRouteStep L4254, normalizeOrganizationPackageRouteOrders L4297, getDepartmentDesignatedOfficial L4382, autoDetectGovernanceRoleFromJobTitle L4416, autoDetectAndLinkGovernanceApprover L4450, autoDetectAndSyncAllGovernanceApprovers L4517, getOrganizationPackageStatusForStep L4546, checkNextPackageStepIsAssigned L4575, isOrganizationPackageLocked L4775, organizationPackageReviewerMatchSql L4790, getEvaluationOverrideActor L4795, getOrganizationPackageReviewerDisplayName L4813, notifyUsersForEmployee L4841, notifyOrganizationPackageStepAssignees L4858, getOrganizationPackagePipelineLabel L4961, renderOrganizationPipelineBadge L5020, renderOrganizationPackageAuditTrail L5079, countPendingOrganizationPackagesForUser L5219, isEvaluationInLockedOrganizationPackage L5260, createOrganizationPackageRoute L5278, syncOpenHrProbationaryRoutes L5599, syncOpenNonHrProbationaryRoutes L5657, isEmployeeInOrganizationReviewHierarchy L5795, tryMergeLateMemberPackageIntoSibling L5829, mergeOrganizationPackageAtPendingStage L5853, syncEvaluationToOrganizationPackage L5966, getOrganizationPackageSubmissionSummary L6253, recalculateOrganizationPackageBehaviorScore L6306, getEmployeeSharedBehaviorPackageCohorts L6456, getEmployeePendingPackageReviewAssignments L6476, reassignTransferredEmployeePackageReviews L6495, recalculateSharedBehaviorCohorts L6562, refreshSharedBehaviorAfterEmployeeDeletion L6582, hasOpenProgressiveEvaluationCohort L6651, syncWaitingOrganizationPackages L6684, getLatePackageMembersForSupervisor L6727, getLatePackageMembersForHRManager L6757, getLatePackageMembersForCurrentReviewer L6785, endorseLatePackageMember L6825, finalizeLatePackageMember L6918, applyOrganizationPackageResults L7013, notifyHRPersonnelPackageFinalized L7122, ensureOrganizationPackageGovernanceSteps L7189, syncPendingOrganizationPackageGovernanceApprovers L7320, syncPendingOrganizationPackageBoardApprover L7447, getHRDirectReportByPosition L7460, getHRDepartmentManager L7579, getEmployeeSupervisor L7619, getDeptSupervisorOfEmployee L7750, notifySupervisorOfSelfRating L7846, isSupervisorOfEmployee L8006, recalculateEvaluationScores L8083, getDeptManagerOfEmployee L8166, getDeptManagersOfEmployee L8302, isDeptManagerOfEmployee L8421, notifySupervisorOfReturnedEvaluation L8468, isDeptManagerRole L8593, getEmployeeHRRole L8646, ensureEmployeeEvaluationStatusViewSchema L8660, markEmployeeEvaluationStatusViewed L8683, isSupervisorLevelEmployee L8702, isMainOfficeHumanResourcesEmployee L8714, getOriginalSelfRatingScore L8751, buildAllowedMovementTypes L8818, getBranchEmployeesForDropdown L8836, getPortalStageLabel L8897, applyStageTransition L8930, validateTransferSubmission L8968, checkApprovalAuthorization L9042, getEvaluationScoreCirclesHtml L9072, getExpiringNonRegularEmployees L9102, getEmploymentStatusBadgeStyle L9154, renderEmploymentStatusBadge L9180, ensureEmployeeEditHistorySchema L9190, separateEmployeeAndDisableAccounts L9220, ensureEmployeeSeparationColumns L9265, logEmployeeProfileEdit L9296, getEmployeeEditHistory L9511, formatPHMobileNumber L9582, ensureKraJustificationSchema L9622, saveScoreSectionJustifications L9641, saveKraJustifications L9697, saveBehaviorJustifications L9702, renderRaterScoreWithJustification L9710, evaluationPendingRaterPositionsMap L9742, buildPeerParticipationTooltipHtml L9834, renderEvaluationDevPlanSection L9849
- includes/header.php ? showOffline L755, showOnline L768
- includes/historical-import-controller.php ? historicalImportDate L21, historicalImportRatings L32, historicalCriterionColumn L48, historicalCsvCriteria L60, historicalSaveCsvForm L90, historicalImportValidate L112
- includes/hr-evaluation-history-data.php ? hrHistorySql L5, hrHistoryRows L34, hrHistorySelect L47, hrHistoryDetail L64, hrHistoryPage L70, hrHistoryPageUrl L142
- includes/hr-history-pagination.php
- includes/hr-supervisor-succession.php ? hrSupervisorPositionSql L3, effectiveHRSupervisorPosition L27, hrEvaluationReviewerSql L34
- includes/individual-evaluation-workflow.php ? ensureAnnualVpSettings L3, annualParticipantSql L21, annualReviewOnlyVp L28, ensureIndividualEvaluationSchema L37, annualCutoffDateForPeriod L69, annualEmployeeEligibilityDate L74, annualIsEligibleForPeriod L93, individualAssessmentDates L100, individualTemplateDates L120, individualIsCycle L132, individualRegisterSubmission L137, individualRequiredRater L172, individualApprovalReady L177, individualNotifyTemplateAvailability L183, individualTemplateEligibilitySql L199, individualPendingPeerCount L207
- includes/individual-template-period-fields.php ? sync L11
- includes/initial-evaluation-period.php ? initialEvaluationPeriod L3
- includes/manager-hiring-analytics.php ? initHiringAnimation L231, rise L236
- includes/manager-history-modal.php
- includes/modal-pop-animation.php
- includes/performance-evaluation-heading.php
- includes/performance-evaluation-priority.php ? performanceEvaluationPriorityCategory L3, performanceEvaluationDefaultCategory L12
- includes/profile-settings-shared.php
- includes/quarterly-cycle-start-panel.php
- includes/quarterly-evaluation-page.php ? quarterlyEffectiveRating L834, updateQuarterlyProgress L839, quarterlyReadPlans L885, quarterlyValidatePlanFields L890, quarterlyUpdatePlanLayout L897, quarterlyAddPlanRow L905, quarterlyRenderPlanSummary L925, saveQuarterlyRatingDraft L945, restoreQuarterlyRatingDraft L952, formatQuarterlyRatingDecimal L982, renderQuarterlyRatingPreview L1017, renderQuarterlyRatingTables L1023, updateQuarterlyProposedResult L1070, filterQuarterlyRoster L1098
- includes/quarterly-evaluations.php ? quarterlyCoreValues L3, quarterlyQuery L17, quarterlyValidateTemplateKras L32, ensureQuarterlyEvaluationSchema L48, quarterlyUsesPeerWorkflow L123, quarterlyActor L129, quarterlyIsHrDepartment L140, quarterlyIsApDepartment L145, quarterlyIsAuditDepartment L150, quarterlyUsesDepartmentCycle L155, quarterlyUsesManagedCycle L163, quarterlyCanOwnCycle L168, quarterlyCycleOwnerName L177, quarterlyCanViewCycleSetup L187, quarterlyPresidentApPreviewDepartmentId L200, quarterlyPresidentAuditPreviewDepartmentId L219, quarterlyExternalPreviewDepartments L237, quarterlyPortal L252, quarterlyUrl L257, quarterlyCanRate L275, quarterlyMember L281, quarterlyRosterEligibilitySql L301, quarterlyExpectedPeers L307, quarterlyCycleRosterPreview L317, quarterlyCyclePositionReadinessRows L384, quarterlyApCycleReadyToStart L422, quarterlySyncApCycleReadinessNotification L435, quarterlyStartCycle L453, quarterlyCancelCycle L458, quarterlyCycleForSelfRating L476, quarterlySyncApCycleRoster L499, quarterlyAssertSnapshotActive L529, quarterlyCanFinalize L541, quarterlyCanRateBeforeSelf L551, quarterlyCanSeeNames L557, quarterlyValidateScores L563, quarterlyCalculate L578, quarterlyKraRows L605, quarterlyPeers L613, quarterlyCandidate L623, quarterlyApplyCoreAdjustments L630, quarterlyReviewToken L645, quarterlyRegisterSubmission L653, quarterlyReturnEvaluation L759, quarterlyNotifyCycleRaters L782, quarterlyNotifyEmployee L808, quarterlyNotifyHeads L819, quarterlyNotifyHrOfCompletion L831, quarterlySubmitPeers L865, quarterlyApproveKra L935, quarterlyResolveReviewOverrides L958, quarterlyReviewAndRate L976, quarterlyValidateDevelopmentPlans L1020, quarterlyRefreshApprovedResult L1040, quarterlyUpdateCycleCompletion L1079, quarterlyRejectCycle L1149, quarterlyApplyKraRatings L1197, quarterlyFinalize L1214, quarterlyPendingReviewCount L1257, quarterlyPendingCount L1273
- includes/quarterly-result-cards.php
- includes/seeded-evaluation-forms.php ? bindSeededEvaluationFormsToAccount L3
- includes/session-check.php ? checkRole L89
- includes/staff-employee-access.php ? ensureStaffEmployeeAccessSchema L10, staffCanManageEmployees L58, countPendingEmployeeAddRequests L92, assertNoDuplicateEmployeeOrPendingAdd L124, normalizePdsPeriodDate L172, insertEmployeeRecordFromPayload L187, submitEmployeeAddRequest L646, approveEmployeeAddRequest L699, notifyActiveHrManagers L749
- includes/succession-endorsements-view.php ? updateTabCounts L789, renderEndorsements L801, selectStatus L830
- includes/succession-endorsements.php ? successionEndorsementTableReady L3, successionHasCeoAccount L8, successionIsCeoUser L15, successionNotifyCeo L27, successionNotifyRole L37, successionHandlePost L48, successionListEndorsements L169
- includes/succession-scoring.php ? successionComputeCredentialBonus L8
- includes/supervisor-hiring-analytics.php ? initHiringAnimation L192, rise L197
- includes/supervisor-history-modal.php
- includes/template-position-display.php ? render L10

### Database dictionary

Baseline declarations, including column types, keys and integrity rules. Each table groups records of the entity named in its heading. Later schema changes require installation-specific reconciliation.

#### branches

|Field or constraint|Definition|
|---|---|
| branch_id | INT AUTO_INCREMENT PRIMARY KEY |
| branch_name | VARCHAR(100) NOT NULL |
| location | VARCHAR(255) NOT NULL |
| is_active | TINYINT(1) DEFAULT 1 |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| deleted_at | TIMESTAMP NULL DEFAULT NULL |
| INDEX | idx_branch_status (is_active, deleted_at) |

#### rank_categories

|Field or constraint|Definition|
|---|---|
| rank_category_id | INT AUTO_INCREMENT PRIMARY KEY |
| rank_name | VARCHAR(50) NOT NULL |
| level_order | INT NOT NULL |
| is_active | TINYINT(1) DEFAULT 1 |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| INDEX | idx_rank_order (level_order) |

#### departments

|Field or constraint|Definition|
|---|---|
| department_id | INT AUTO_INCREMENT PRIMARY KEY |
| department_name | VARCHAR(100) NOT NULL |
| description | TEXT NULL |
| is_active | TINYINT(1) DEFAULT 1 |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| deleted_at | TIMESTAMP NULL DEFAULT NULL |
| INDEX | idx_department_status (is_active, deleted_at) |

#### job_titles

|Field or constraint|Definition|
|---|---|
| job_title_id | INT AUTO_INCREMENT PRIMARY KEY |
| job_title | VARCHAR(200) NOT NULL |
| rank_category_id | INT |
| department_id | INT |
| is_active | TINYINT(1) DEFAULT 1 |
| is_head | TINYINT(1) DEFAULT 0 |
| reports_to | INT NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| FOREIGN | KEY (rank_category_id) REFERENCES rank_categories(rank_category_id) |
| FOREIGN | KEY (department_id) REFERENCES departments(department_id) |
| FOREIGN | KEY (reports_to) REFERENCES job_titles(job_title_id) ON DELETE SET NULL |
| INDEX | idx_job_title (job_title) |
| INDEX | idx_rank_category (rank_category_id) |
| INDEX | idx_department (department_id) |

#### employees

|Field or constraint|Definition|
|---|---|
| employee_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_code | VARCHAR(30) NULL UNIQUE |
| first_name | VARCHAR(100) NOT NULL |
| last_name | VARCHAR(100) NOT NULL |
| middle_name | VARCHAR(100) NULL |
| name_extension | VARCHAR(10) NULL |
| date_of_birth | DATE NULL |
| place_of_birth | VARCHAR(255) NULL |
| gender | ENUM('Male', 'Female', 'Other', 'Preferred not to say') NULL |
| civil_status | ENUM('Single', 'Married', 'Widowed', 'Separated', 'Other') NULL |
| hire_date | DATE NOT NULL |
| job_title | VARCHAR(150) NULL |
| job_title_id | INT NULL |
| department_id | INT NULL |
| rank_category_id | INT NULL |
| branch_id | INT NULL |
| reports_to | INT NULL |
| employment_status | ENUM('OJT', 'Probationary', 'Project Based', 'Regular', 'Separated', 'Trainee', 'AWOL', 'Retirement', 'Death', 'Permanent or Total Disability', 'Resignation', 'Failed in Training', 'Termination for Cause', 'Others') DEFAULT 'Regular' |
| probationary_regularization_eligible | TINYINT(1) NOT NULL DEFAULT 0 |
| probationary_eligible_evaluation_id | INT NULL |
| probationary_eligible_at | DATETIME NULL |
| regularization_effective_date | DATE NULL |
| probationary_next_evaluation_type | VARCHAR(20) NULL |
| probationary_next_evaluation_due_date | DATE NULL |
| employment_type | ENUM('Full-time', 'Part-time') DEFAULT 'Full-time' |
| contract_start_date | DATE NULL |
| contract_end_date | DATE NULL |
| separation_date | DATE NULL DEFAULT NULL |
| separation_remarks | TEXT NULL |
| profile_picture | VARCHAR(255) NULL |
| is_active | TINYINT(1) DEFAULT 1 |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| deleted_at | TIMESTAMP NULL DEFAULT NULL |
| CONSTRAINT | fk_employees_department FOREIGN KEY (department_id) REFERENCES departments(department_id) ON DELETE SET NULL |
| CONSTRAINT | fk_employees_branch FOREIGN KEY (branch_id) REFERENCES branches(branch_id) ON DELETE SET NULL |
| CONSTRAINT | fk_employees_job_title FOREIGN KEY (job_title_id) REFERENCES job_titles(job_title_id) ON DELETE SET NULL |
| CONSTRAINT | fk_employees_rank_category FOREIGN KEY (rank_category_id) REFERENCES rank_categories(rank_category_id) ON DELETE SET NULL |
| INDEX | idx_employee_names (last_name, first_name) |
| INDEX | idx_employee_dept (department_id, branch_id) |
| INDEX | idx_employee_reports_to (reports_to) |
| INDEX | idx_employee_employment_status (employment_status, is_active, deleted_at) |

#### users

|Field or constraint|Definition|
|---|---|
| user_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NULL |
| username | VARCHAR(50) NOT NULL UNIQUE |
| email | VARCHAR(100) NOT NULL UNIQUE |
| password_hash | VARCHAR(255) NOT NULL |
| full_name | VARCHAR(100) NOT NULL |
| profile_picture | VARCHAR(255) NULL |
| role | ENUM('Admin', 'HR Manager', 'HR Supervisor', 'HR Staff', 'Employee', 'President and CEO') NOT NULL |
| branch_id | INT NULL |
| is_active | TINYINT(1) DEFAULT 1 |
| portal_login_failures | TINYINT UNSIGNED NOT NULL DEFAULT 0 |
| portal_locked_until | DATETIME NULL |
| account_hold | TINYINT(1) NOT NULL DEFAULT 0 |
| account_hold_reason | TEXT NULL |
| account_hold_at | DATETIME NULL |
| account_hold_movement_id | INT NULL |
| first_login_completed | TINYINT(1) DEFAULT 0 |
| must_change_password | TINYINT(1) NOT NULL DEFAULT 0 |
| sidebar_collapse_mode | ENUM('hidden', 'compact') NOT NULL DEFAULT 'hidden' |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| deleted_at | TIMESTAMP NULL DEFAULT NULL |
| FOREIGN | KEY (branch_id) REFERENCES branches(branch_id) ON DELETE SET NULL |
| FOREIGN | KEY (employee_id) REFERENCES employees(employee_id) ON DELETE SET NULL |
| INDEX | idx_user_role (role) |
| INDEX | idx_user_role_status (is_active, deleted_at) |

#### employee_pds_submissions

|Field or constraint|Definition|
|---|---|
| submission_id |   INT AUTO_INCREMENT PRIMARY KEY |
| employee_id |     INT NOT NULL |
| submitted_by |    INT NOT NULL |
| status |          ENUM('Draft','Submitted','Under Review','Approved','Rejected','Changes Requested') DEFAULT 'Draft' |
| hr_notes |        TEXT NULL |
| reviewed_by |     INT NULL |
| reviewed_at |     DATETIME NULL |
| submitted_at |    DATETIME NULL |
| created_at |      TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at |      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| CONSTRAINT | fk_pds_employee    FOREIGN KEY (employee_id)  REFERENCES employees(employee_id) ON DELETE CASCADE |
| CONSTRAINT | fk_pds_submitter   FOREIGN KEY (submitted_by) REFERENCES users(user_id)         ON DELETE CASCADE |
| CONSTRAINT | fk_pds_reviewer    FOREIGN KEY (reviewed_by)  REFERENCES users(user_id)         ON DELETE SET NULL |
| INDEX | idx_pds_status (status, employee_id) |
| INDEX | idx_pds_submitted_at (submitted_at) |

#### employee_details

|Field or constraint|Definition|
|---|---|
| detail_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| height_m | DECIMAL(4,2) NULL |
| weight_kg | DECIMAL(5,2) NULL |
| blood_type | VARCHAR(5) NULL |
| citizenship | VARCHAR(100) DEFAULT 'Filipino' |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| CONSTRAINT | fk_details_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |
| UNIQUE | KEY uniq_details_employee (employee_id) |

#### employee_government_ids

|Field or constraint|Definition|
|---|---|
| id_entry_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| sss_number | VARCHAR(50) NULL |
| philhealth_number | VARCHAR(50) NULL |
| pagibig_number | VARCHAR(50) NULL |
| tin_number | VARCHAR(50) NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| CONSTRAINT | fk_ids_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |
| UNIQUE | KEY uniq_ids_employee (employee_id) |

#### employee_addresses

|Field or constraint|Definition|
|---|---|
| address_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| address_type | ENUM('Residential', 'Permanent') NOT NULL |
| region | VARCHAR(150) NULL |
| house_no | VARCHAR(100) NULL |
| street | VARCHAR(150) NULL |
| subdivision | VARCHAR(150) NULL |
| barangay | VARCHAR(150) NULL |
| city | VARCHAR(150) NULL |
| province | VARCHAR(150) NULL |
| zip_code | VARCHAR(10) NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| CONSTRAINT | fk_addresses_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |
| UNIQUE | KEY uniq_employee_address_type (employee_id, address_type) |

#### employee_contacts

|Field or constraint|Definition|
|---|---|
| contact_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| telephone_number | VARCHAR(20) NULL |
| mobile_number | VARCHAR(20) NULL |
| personal_email | VARCHAR(100) NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| CONSTRAINT | fk_contacts_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |
| UNIQUE | KEY uniq_contacts_employee (employee_id) |

#### employee_emergency_contacts

|Field or constraint|Definition|
|---|---|
| emergency_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| contact_name | VARCHAR(150) NOT NULL |
| relationship | VARCHAR(50) NULL |
| contact_number | VARCHAR(20) NOT NULL |
| is_primary | TINYINT(1) NOT NULL DEFAULT 0 |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| CONSTRAINT | fk_emergency_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |
| INDEX | idx_emergency_employee (employee_id) |

#### employee_disclosures

|Field or constraint|Definition|
|---|---|
| disclosure_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| is_related_to_company | TINYINT(1) DEFAULT 0 |
| related_details | TEXT NULL |
| has_admin_offense | TINYINT(1) DEFAULT 0 |
| admin_offense_details | TEXT NULL |
| has_criminal_charge | TINYINT(1) DEFAULT 0 |
| criminal_charge_details | TEXT NULL |
| has_criminal_conviction | TINYINT(1) DEFAULT 0 |
| criminal_conviction_details | TEXT NULL |
| has_been_separated | TINYINT(1) DEFAULT 0 |
| separation_details | TEXT NULL |
| is_pwd | TINYINT(1) DEFAULT 0 |
| pwd_details | TEXT NULL |
| is_solo_parent | TINYINT(1) DEFAULT 0 |
| solo_parent_details | TEXT NULL |
| has_recent_hospital | TINYINT(1) DEFAULT 0 |
| hospital_details | TEXT NULL |
| has_current_treatment | TINYINT(1) DEFAULT 0 |
| treatment_details | TEXT NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| CONSTRAINT | fk_disclosures_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |
| UNIQUE | KEY uniq_disclosures_employee (employee_id) |

#### employee_family

|Field or constraint|Definition|
|---|---|
| family_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| member_type | ENUM('Spouse', 'Father', 'Mother') NOT NULL |
| surname | VARCHAR(100) NULL |
| first_name | VARCHAR(100) NULL |
| middle_name | VARCHAR(100) NULL |
| name_extension | VARCHAR(10) NULL |
| occupation | VARCHAR(150) NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| CONSTRAINT | fk_family_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |
| UNIQUE | KEY uniq_family_member_type (employee_id, member_type) |

#### employee_children

|Field or constraint|Definition|
|---|---|
| child_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| surname | VARCHAR(100) NULL |
| first_name | VARCHAR(100) NULL |
| middle_name | VARCHAR(100) NULL |
| date_of_birth | DATE NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| CONSTRAINT | fk_children_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |

#### employee_siblings

|Field or constraint|Definition|
|---|---|
| sibling_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| surname | VARCHAR(100) NULL |
| first_name | VARCHAR(100) NULL |
| middle_name | VARCHAR(100) NULL |
| date_of_birth | DATE NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| CONSTRAINT | fk_siblings_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |

#### employee_education

|Field or constraint|Definition|
|---|---|
| education_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| education_level | ENUM('Elementary', 'Secondary', 'Senior High School', 'Vocational', 'College', 'Graduate Studies') NOT NULL |
| school_name | VARCHAR(255) NULL |
| degree_course | VARCHAR(255) NULL |
| period_from | DATE NULL |
| period_to | DATE NULL |
| highest_level_units | VARCHAR(100) NULL |
| year_graduated | VARCHAR(10) NULL |
| honors_received | VARCHAR(255) NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| CONSTRAINT | fk_edu_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |

#### employee_work_experience

|Field or constraint|Definition|
|---|---|
| work_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| date_from | DATE NULL |
| date_to | DATE NULL |
| job_title | VARCHAR(150) NULL |
| company_name | VARCHAR(255) NULL |
| monthly_salary | DECIMAL(12,2) NULL |
| appointment_status | VARCHAR(100) NULL |
| reason_for_leaving | TEXT NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| CONSTRAINT | fk_work_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |

#### evaluation_templates

|Field or constraint|Definition|
|---|---|
| template_id | INT AUTO_INCREMENT PRIMARY KEY |
| template_name | VARCHAR(150) NOT NULL |
| description | TEXT NULL |
| target_department | VARCHAR(100) NULL |
| target_department_id | INT NULL |
| target_job_title_id | INT NULL |
| behavior_framework_code | VARCHAR(80) NULL |
| behavior_framework_version | VARCHAR(40) NULL |
| evaluation_type | ENUM('Initial','Final','Quarterly','Annual') DEFAULT 'Annual' |
| shared_manager_form | TINYINT NOT NULL DEFAULT 0 |
| individual_workflow | TINYINT NOT NULL DEFAULT 0 |
| assessment_from | DATE NULL |
| assessment_to | DATE NULL |
| kra_weight | DECIMAL(5,2) DEFAULT 80.00 |
| behavior_weight | DECIMAL(5,2) DEFAULT 20.00 |
| form_code | VARCHAR(50) DEFAULT 'HRD Form-013.01' |
| revision_date | DATE NULL |
| effective_date_form | DATE NULL |
| status | ENUM('Draft', 'Active', 'Archived') DEFAULT 'Draft' |
| created_by | INT NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| deleted_at | TIMESTAMP NULL DEFAULT NULL |
| CONSTRAINT | fk_template_creator FOREIGN KEY (created_by) REFERENCES users(user_id) ON DELETE SET NULL |
| CONSTRAINT | fk_template_department FOREIGN KEY (target_department_id) REFERENCES departments(department_id) ON DELETE SET NULL |
| CONSTRAINT | fk_template_position FOREIGN KEY (target_job_title_id) REFERENCES job_titles(job_title_id) ON DELETE SET NULL |
| INDEX | idx_template_status (status, deleted_at) |

#### evaluation_template_positions

|Field or constraint|Definition|
|---|---|
| evaluation_template_position_id | INT AUTO_INCREMENT PRIMARY KEY |
| template_id | INT NOT NULL |
| job_title_id | INT NOT NULL |
| UNIQUE | KEY uq_evaluation_template_position (template_id, job_title_id) |
| INDEX | idx_evaluation_template_position (job_title_id) |
| CONSTRAINT | fk_etp_template FOREIGN KEY (template_id) REFERENCES evaluation_templates(template_id) ON DELETE CASCADE |
| CONSTRAINT | fk_etp_job_title FOREIGN KEY (job_title_id) REFERENCES job_titles(job_title_id) ON DELETE CASCADE |

#### evaluation_criteria

|Field or constraint|Definition|
|---|---|
| criterion_id | INT AUTO_INCREMENT PRIMARY KEY |
| template_id | INT NOT NULL |
| section | ENUM('KRA','Behavior') DEFAULT 'KRA' |
| criterion_name | VARCHAR(150) NOT NULL |
| description | TEXT NULL |
| kpi_description | TEXT NULL |
| weight | DECIMAL(5,2) NOT NULL |
| scoring_method | ENUM('Scale_1_5', 'Scale_1_10', 'Percentage', 'Scale_1_4') DEFAULT 'Scale_1_4' |
| sort_order | INT DEFAULT 0 |
| is_custom | TINYINT(1) DEFAULT 0 |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| CONSTRAINT | fk_criteria_template FOREIGN KEY (template_id) REFERENCES evaluation_templates(template_id) ON DELETE CASCADE |

#### evaluations

|Field or constraint|Definition|
|---|---|
| evaluation_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| template_id | INT NOT NULL |
| evaluation_type | ENUM('Initial','Final','Quarterly','Annual') DEFAULT 'Annual' |
| evaluation_period_start | DATE NULL |
| evaluation_period_end | DATE NULL |
| submitted_by | INT NULL |
| assigned_by | INT NULL |
| assigned_at | DATETIME NULL |
| endorsed_by | INT NULL |
| approved_by | INT NULL |
| supervisor_confirmed_by | INT NULL |
| supervisor_confirmed_date | DATETIME NULL |
| supervisor_altered_scores | TINYINT(1) DEFAULT 0 |
| sent_to_hr_date | DATETIME NULL |
| sent_to_hr_by | INT NULL |
| status | ENUM('Draft', 'Pending Self-Rating', 'Pending Reporting Review', 'Pending Dept Supervisor', 'Pending Dept Manager', 'Pending Supervisor', 'Pending HR Consolidation', 'Pending Team Consolidation', 'Pending Manager', 'Supervisor Confirmed', 'Approved', 'Imported', 'Rejected', 'Returned') DEFAULT 'Draft' |
| total_score | DECIMAL(5,2) NULL |
| kra_subtotal | DECIMAL(5,2) NULL |
| behavior_average | DECIMAL(5,2) NULL |
| performance_level | VARCHAR(50) NULL |
| submitted_date | DATETIME NULL |
| endorsed_date | DATETIME NULL |
| approved_date | DATETIME NULL |
| staff_comments | TEXT NULL |
| employee_consent_agreed | TINYINT(1) DEFAULT 0 |
| employee_signature_data | LONGTEXT NULL |
| employee_signed_at | DATETIME NULL |
| supervisor_comments | TEXT NULL |
| supervisor_rating | DECIMAL(5,2) NULL |
| manager_comments | TEXT NULL |
| manager_rating | DECIMAL(5,2) NULL |
| evaluator_comments | TEXT NULL |
| current_position | VARCHAR(150) NULL |
| months_in_position | INT NULL |
| desired_position | VARCHAR(150) NULL |
| target_date | DATE NULL |
| career_growth_suited | TINYINT(1) DEFAULT 0 |
| career_growth_details | TEXT NULL |
| hr_received_date | DATE NULL |
| hr_received_by | INT NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| deleted_at | TIMESTAMP NULL DEFAULT NULL |
| CONSTRAINT | fk_eval_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |
| CONSTRAINT | fk_eval_template FOREIGN KEY (template_id) REFERENCES evaluation_templates(template_id) ON DELETE CASCADE |
| CONSTRAINT | fk_eval_submitter FOREIGN KEY (submitted_by) REFERENCES users(user_id) ON DELETE SET NULL |
| CONSTRAINT | fk_eval_assigner FOREIGN KEY (assigned_by) REFERENCES users(user_id) ON DELETE SET NULL |
| CONSTRAINT | fk_eval_endorser FOREIGN KEY (endorsed_by) REFERENCES users(user_id) ON DELETE SET NULL |
| CONSTRAINT | fk_eval_approver FOREIGN KEY (approved_by) REFERENCES users(user_id) ON DELETE SET NULL |
| INDEX | idx_eval_status (status, deleted_at) |
| INDEX | idx_eval_date (approved_date, submitted_date) |

#### probationary_evaluation_reviews

|Field or constraint|Definition|
|---|---|
| evaluation_id | INT NOT NULL PRIMARY KEY |
| recommendation | VARCHAR(40) NULL |
| recommendation_reason | TEXT NULL |
| immediate_head_user_id | INT NULL |
| immediate_head_signature_data | LONGTEXT NULL |
| immediate_head_signed_at | DATETIME NULL |
| employee_acknowledged_by | INT NULL |
| employee_ack_signature_data | LONGTEXT NULL |
| employee_acknowledged_at | DATETIME NULL |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| CONSTRAINT | fk_probationary_review_evaluation FOREIGN KEY (evaluation_id) REFERENCES evaluations(evaluation_id) ON DELETE CASCADE |
| CONSTRAINT | fk_probationary_review_head FOREIGN KEY (immediate_head_user_id) REFERENCES users(user_id) ON DELETE SET NULL |
| CONSTRAINT | fk_probationary_review_employee FOREIGN KEY (employee_acknowledged_by) REFERENCES users(user_id) ON DELETE SET NULL |

#### regularization_requests

|Field or constraint|Definition|
|---|---|
| request_id | INT AUTO_INCREMENT PRIMARY KEY |
| evaluation_id | INT NOT NULL UNIQUE |
| employee_id | INT NOT NULL |
| recommended_by | INT NOT NULL |
| recommendation_reason | TEXT NOT NULL |
| status | ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending' |
| decided_by | INT NULL |
| decided_at | DATETIME NULL |
| effective_date | DATE NULL |
| decision_reason | TEXT NULL |
| created_at | DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP |
| INDEX | idx_regularization_status (status, created_at) |
| CONSTRAINT | fk_reg_request_eval FOREIGN KEY (evaluation_id) REFERENCES evaluations(evaluation_id) ON DELETE CASCADE |
| CONSTRAINT | fk_reg_request_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |

#### evaluation_scores

|Field or constraint|Definition|
|---|---|
| score_id | INT AUTO_INCREMENT PRIMARY KEY |
| evaluation_id | INT NOT NULL |
| criterion_id | INT NOT NULL |
| score_value | DECIMAL(5,2) NOT NULL |
| weighted_score | DECIMAL(5,2) NOT NULL |
| supervisor_override_score | DECIMAL(5,2) NULL DEFAULT NULL |
| supervisor_override_by | INT NULL DEFAULT NULL |
| supervisor_override_at | DATETIME NULL DEFAULT NULL |
| manager_override_score | DECIMAL(5,2) NULL DEFAULT NULL |
| manager_override_by | INT NULL DEFAULT NULL |
| manager_override_at | DATETIME NULL DEFAULT NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| CONSTRAINT | fk_score_eval FOREIGN KEY (evaluation_id) REFERENCES evaluations(evaluation_id) ON DELETE CASCADE |
| CONSTRAINT | fk_score_criteria FOREIGN KEY (criterion_id) REFERENCES evaluation_criteria(criterion_id) ON DELETE CASCADE |

#### evaluation_dev_plans

|Field or constraint|Definition|
|---|---|
| plan_id | INT AUTO_INCREMENT PRIMARY KEY |
| evaluation_id | INT NOT NULL |
| improvement_area | TEXT NULL |
| support_needed | TEXT NULL |
| time_frame | VARCHAR(100) NULL |
| sort_order | INT DEFAULT 0 |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| CONSTRAINT | fk_devplan_eval FOREIGN KEY (evaluation_id) REFERENCES evaluations(evaluation_id) ON DELETE CASCADE |

#### career_movements

|Field or constraint|Definition|
|---|---|
| movement_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| movement_type | ENUM('Promotion', 'Transfer', 'Demotion', 'Role Change') NOT NULL |
| previous_position | VARCHAR(100) NULL |
| new_position | VARCHAR(100) NOT NULL |
| previous_branch_id | INT NULL |
| new_branch_id | INT NULL |
| previous_department_name | VARCHAR(150) NULL |
| new_department_name | VARCHAR(150) NULL |
| effective_date | DATE NOT NULL |
| reason | TEXT NULL |
| logged_by | INT NULL |
| approved_by | INT NULL |
| decision_date | DATETIME NULL |
| manager_comments | TEXT NULL |
| approval_status | ENUM('Pending', 'Approved', 'Rejected') DEFAULT 'Pending' |
| is_applied | TINYINT(1) DEFAULT 0 |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| CONSTRAINT | fk_career_progression_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |
| CONSTRAINT | fk_career_progression_logger FOREIGN KEY (logged_by) REFERENCES users(user_id) ON DELETE SET NULL |
| CONSTRAINT | fk_career_progression_approver FOREIGN KEY (approved_by) REFERENCES users(user_id) ON DELETE SET NULL |
| CONSTRAINT | fk_career_progression_prev_branch FOREIGN KEY (previous_branch_id) REFERENCES branches(branch_id) ON DELETE SET NULL |
| CONSTRAINT | fk_career_progression_new_branch FOREIGN KEY (new_branch_id) REFERENCES branches(branch_id) ON DELETE SET NULL |

#### notifications

|Field or constraint|Definition|
|---|---|
| notification_id | INT AUTO_INCREMENT PRIMARY KEY |
| user_id | INT NOT NULL |
| title | VARCHAR(200) NOT NULL |
| message | TEXT NOT NULL |
| link | VARCHAR(255) NULL |
| category | VARCHAR(32) NULL |
| needs_action | TINYINT(1) NOT NULL DEFAULT 0 |
| is_read | TINYINT(1) DEFAULT 0 |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| CONSTRAINT | fk_notif_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE |

#### audit_logs

|Field or constraint|Definition|
|---|---|
| log_id | INT AUTO_INCREMENT PRIMARY KEY |
| user_id | INT NULL |
| action_type | VARCHAR(50) NOT NULL |
| entity_type | VARCHAR(50) NOT NULL |
| module_name | VARCHAR(100) NULL |
| entity_id | INT NULL |
| target_employee_id | INT NULL |
| details | TEXT NULL |
| previous_value | TEXT NULL |
| new_value | TEXT NULL |
| branch_id | INT NULL |
| department_id | INT NULL |
| ip_address | VARCHAR(45) NULL |
| user_agent | VARCHAR(500) NULL |
| action_status | ENUM('Successful','Failed','Cancelled') NOT NULL DEFAULT 'Successful' |
| timestamp | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| CONSTRAINT | fk_audit_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE SET NULL |

#### system_settings

|Field or constraint|Definition|
|---|---|
| setting_key | VARCHAR(100) PRIMARY KEY |
| setting_value | TEXT NULL |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |

#### employee_trainings

|Field or constraint|Definition|
|---|---|
| training_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| date_from | DATE NULL |
| date_to | DATE NULL |
| training_title | VARCHAR(255) NULL |
| training_type | VARCHAR(100) NULL |
| no_of_hours | DECIMAL(7,2) NULL |
| conducted_by | VARCHAR(255) NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| CONSTRAINT | fk_train_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |

#### employee_voluntary_work

|Field or constraint|Definition|
|---|---|
| voluntary_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| date_from | DATE NULL |
| date_to | DATE NULL |
| organization_name | VARCHAR(255) NULL |
| organization_address | TEXT NULL |
| no_of_hours | DECIMAL(7,2) NULL |
| position_nature | VARCHAR(255) NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| CONSTRAINT | fk_vol_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |

#### employee_eligibility

|Field or constraint|Definition|
|---|---|
| eligibility_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| license_title | VARCHAR(255) NULL |
| date_from | DATE NULL |
| date_to | DATE NULL |
| license_number | VARCHAR(100) NULL |
| date_of_exam | DATE NULL |
| place_of_exam | VARCHAR(255) NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| CONSTRAINT | fk_elig_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |

#### employee_skills

|Field or constraint|Definition|
|---|---|
| skill_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| skill_name | VARCHAR(255) NOT NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| CONSTRAINT | fk_skill_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |

#### employee_recognitions

|Field or constraint|Definition|
|---|---|
| recognition_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| recognition_title | VARCHAR(255) NOT NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| CONSTRAINT | fk_recog_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |

#### employee_memberships

|Field or constraint|Definition|
|---|---|
| membership_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| organization_name | VARCHAR(255) NOT NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| CONSTRAINT | fk_member_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |

#### employee_real_properties

|Field or constraint|Definition|
|---|---|
| property_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| description | VARCHAR(255) NULL |
| kind | VARCHAR(100) NULL |
| exact_location | TEXT NULL |
| assessed_value | DECIMAL(14,2) NULL |
| market_value | DECIMAL(14,2) NULL |
| acquisition_year_mode | VARCHAR(100) NULL |
| acquisition_cost | DECIMAL(14,2) NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| CONSTRAINT | fk_real_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |

#### employee_personal_properties

|Field or constraint|Definition|
|---|---|
| property_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| description | VARCHAR(255) NULL |
| year_acquired | VARCHAR(10) NULL |
| acquisition_cost | DECIMAL(14,2) NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| CONSTRAINT | fk_pers_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |

#### employee_liabilities

|Field or constraint|Definition|
|---|---|
| liability_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| nature_of_liability | VARCHAR(255) NULL |
| creditor_name | VARCHAR(255) NULL |
| outstanding_balance | DECIMAL(14,2) NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| CONSTRAINT | fk_liab_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |

#### employee_references

|Field or constraint|Definition|
|---|---|
| reference_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| reference_name | VARCHAR(200) NULL |
| reference_address | TEXT NULL |
| reference_telephone | VARCHAR(50) NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| CONSTRAINT | fk_ref_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |

#### login_attempts

|Field or constraint|Definition|
|---|---|
| attempt_id | INT AUTO_INCREMENT PRIMARY KEY |
| ip_address | VARCHAR(45) NOT NULL |
| identifier | VARCHAR(100) NOT NULL |
| attempt_time | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| INDEX | idx_ip_time (ip_address, attempt_time) |
| INDEX | idx_identifier_time (identifier, attempt_time) |

#### evaluation_governance_approvers

|Field or constraint|Definition|
|---|---|
| governance_approver_id | INT AUTO_INCREMENT PRIMARY KEY |
| governance_type | ENUM('Board of Directors','Audit Committee','President','Division VP') NOT NULL |
| department_id | INT NULL |
| employee_id | INT NULL |
| user_id | INT NULL |
| is_active | TINYINT(1) NOT NULL DEFAULT 1 |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| UNIQUE | KEY uq_governance_employee (governance_type, department_id, employee_id) |
| CONSTRAINT | fk_governance_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |
| CONSTRAINT | fk_governance_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE SET NULL |
| CONSTRAINT | fk_governance_department FOREIGN KEY (department_id) REFERENCES departments(department_id) ON DELETE CASCADE |

#### evaluation_packages

|Field or constraint|Definition|
|---|---|
| package_id | INT AUTO_INCREMENT PRIMARY KEY |
| department_id | INT NOT NULL |
| template_id | INT NOT NULL |
| evaluation_type | ENUM('Initial','Final','Quarterly','Annual') NOT NULL DEFAULT 'Annual' |
| period_start | DATE NOT NULL |
| period_end | DATE NOT NULL |
| consolidator_employee_id | INT NULL |
| shared_behavior_score | DECIMAL(5,2) NULL |
| current_step_order | INT NULL |
| status | ENUM('Pending Self-Ratings','Pending Consolidation','Pending Review','Pending Audit Approval','Pending Board Approval','Approved and Applied','Returned','Cancelled') NOT NULL DEFAULT 'Pending Self-Ratings' |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| UNIQUE | KEY uq_evaluation_package (department_id, template_id, period_start, period_end) |
| INDEX | idx_package_status (status, current_step_order) |
| CONSTRAINT | fk_package_department FOREIGN KEY (department_id) REFERENCES departments(department_id) |
| CONSTRAINT | fk_package_template FOREIGN KEY (template_id) REFERENCES evaluation_templates(template_id) |
| CONSTRAINT | fk_package_consolidator FOREIGN KEY (consolidator_employee_id) REFERENCES employees(employee_id) ON DELETE SET NULL |

#### evaluation_package_members

|Field or constraint|Definition|
|---|---|
| package_id | INT NOT NULL |
| evaluation_id | INT NOT NULL |
| member_status | ENUM('Normal','Late Rejoined','Pending Supervisor Catchup','Pending HR Catchup','Catchup Endorsed','Catchup Complete') NOT NULL DEFAULT 'Normal' |
| joined_at_step | INT NULL |
| PRIMARY | KEY (package_id, evaluation_id) |
| CONSTRAINT | fk_package_member_package FOREIGN KEY (package_id) REFERENCES evaluation_packages(package_id) ON DELETE CASCADE |
| CONSTRAINT | fk_package_member_evaluation FOREIGN KEY (evaluation_id) REFERENCES evaluations(evaluation_id) ON DELETE CASCADE |

#### evaluation_package_route_steps

|Field or constraint|Definition|
|---|---|
| package_route_step_id | INT AUTO_INCREMENT PRIMARY KEY |
| package_id | INT NOT NULL |
| step_order | INT NOT NULL |
| reviewer_employee_id | INT NULL |
| reviewer_user_id | INT NULL |
| step_label | VARCHAR(160) NOT NULL |
| step_type | ENUM('Consolidation','Review','Governance') NOT NULL DEFAULT 'Review' |
| action_status | ENUM('Waiting','Pending','Approved','Returned','Skipped') NOT NULL DEFAULT 'Waiting' |
| acted_at | DATETIME NULL |
| comments | TEXT NULL |
| UNIQUE | KEY uq_package_route_step (package_id, step_order) |
| INDEX | idx_route_reviewer (reviewer_user_id, action_status) |
| CONSTRAINT | fk_route_package FOREIGN KEY (package_id) REFERENCES evaluation_packages(package_id) ON DELETE CASCADE |
| CONSTRAINT | fk_route_employee FOREIGN KEY (reviewer_employee_id) REFERENCES employees(employee_id) ON DELETE SET NULL |
| CONSTRAINT | fk_route_user FOREIGN KEY (reviewer_user_id) REFERENCES users(user_id) ON DELETE SET NULL |

#### evaluation_package_audit

|Field or constraint|Definition|
|---|---|
| package_audit_id | INT AUTO_INCREMENT PRIMARY KEY |
| package_id | INT NOT NULL |
| user_id | INT NULL |
| action | VARCHAR(80) NOT NULL |
| remarks | TEXT NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| INDEX | idx_package_audit (package_id, created_at) |
| CONSTRAINT | fk_pkg_audit_pkg FOREIGN KEY (package_id) REFERENCES evaluation_packages(package_id) ON DELETE CASCADE |
| CONSTRAINT | fk_pkg_audit_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE SET NULL |

#### employee_change_requests

|Field or constraint|Definition|
|---|---|
| request_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| submitted_by | INT NOT NULL |
| changes_json | LONGTEXT NOT NULL |
| change_summary | TEXT DEFAULT NULL |
| status | ENUM('Pending','Approved','Rejected') DEFAULT 'Pending' |
| reviewed_by | INT DEFAULT NULL |
| reviewed_at | DATETIME DEFAULT NULL |
| manager_notes | TEXT DEFAULT NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| updated_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| INDEX | idx_ecr_status (status, employee_id) |
| CONSTRAINT | fk_ecr_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |
| CONSTRAINT | fk_ecr_submitter FOREIGN KEY (submitted_by) REFERENCES users(user_id) ON DELETE CASCADE |
| CONSTRAINT | fk_ecr_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(user_id) ON DELETE SET NULL |

#### employee_edit_history

|Field or constraint|Definition|
|---|---|
| edit_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| edited_by | INT NOT NULL |
| editor_name | VARCHAR(150) NOT NULL |
| editor_role | VARCHAR(50) NOT NULL |
| step_number | INT DEFAULT NULL |
| step_name | VARCHAR(100) DEFAULT NULL |
| change_summary | TEXT DEFAULT NULL |
| changes_json | LONGTEXT DEFAULT NULL |
| ip_address | VARCHAR(45) DEFAULT NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| INDEX | idx_eeh_emp (employee_id) |
| INDEX | idx_eeh_created (created_at) |

#### employee_profile_correction_requests

|Field or constraint|Definition|
|---|---|
| request_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| submitted_by | INT NOT NULL |
| field_key | VARCHAR(50) NOT NULL |
| description | TEXT NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |
| INDEX | idx_profile_correction_employee (employee_id, created_at) |
| CONSTRAINT | fk_profile_correction_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE |
| CONSTRAINT | fk_profile_correction_submitter FOREIGN KEY (submitted_by) REFERENCES users(user_id) ON DELETE CASCADE |

#### succession_endorsements

|Field or constraint|Definition|
|---|---|
| endorsement_id | INT AUTO_INCREMENT PRIMARY KEY |
| employee_id | INT NOT NULL |
| target_job_title_id | INT NOT NULL |
| recommended_by | INT NOT NULL |
| recommendation_reason | TEXT NOT NULL |
| status | ENUM('Pending HR Review','Pending CEO Approval','Approved','Returned','Rejected') NOT NULL DEFAULT 'Pending HR Review' |
| hr_reviewed_by | INT NULL |
| hr_reviewed_at | DATETIME NULL |
| hr_review_notes | TEXT NULL |
| qualifications_verified | TINYINT(1) NOT NULL DEFAULT 0 |
| opportunity_verified | TINYINT(1) NOT NULL DEFAULT 0 |
| records_verified | TINYINT(1) NOT NULL DEFAULT 0 |
| ceo_decided_by | INT NULL |
| ceo_decided_at | DATETIME NULL |
| ceo_decision_notes | TEXT NULL |
| previous_job_title | VARCHAR(150) NULL |
| applied_at | DATETIME NULL |
| created_at | DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP |
| updated_at | DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP |
| INDEX | idx_succession_employee_status (employee_id, status) |
| INDEX | idx_succession_status_created (status, created_at) |
| CONSTRAINT | fk_succession_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) |
| CONSTRAINT | fk_succession_target FOREIGN KEY (target_job_title_id) REFERENCES job_titles(job_title_id) |
| CONSTRAINT | fk_succession_recommender FOREIGN KEY (recommended_by) REFERENCES users(user_id) |
| CONSTRAINT | fk_succession_hr_reviewer FOREIGN KEY (hr_reviewed_by) REFERENCES users(user_id) ON DELETE SET NULL |
| CONSTRAINT | fk_succession_ceo_decider FOREIGN KEY (ceo_decided_by) REFERENCES users(user_id) ON DELETE SET NULL |

### Selected organizational relationships

```mermaid
erDiagram
    rank_categories ||--o{ job_titles : rank_category_id
    departments ||--o{ job_titles : department_id
    job_titles ||--o{ job_titles : reports_to
    departments ||--o{ employees : department_id
    branches ||--o{ employees : branch_id
    job_titles ||--o{ employees : job_title_id
    rank_categories ||--o{ employees : rank_category_id
    branches ||--o{ users : branch_id
    employees ||--o{ users : employee_id
```

### Coverage and terminology

The static pass indexed 389 first-party PHP, SQL, JavaScript, CSS and Markdown files and extracted 50 baseline tables. The index establishes file coverage, not exhaustive semantic or runtime verification. Duplicate schema copies, per-route access conditions, analytics chart behavior and installation-specific migrations require further reconciliation.

**KRA** means Key Result Area. **PDS** is Personal Data Sheet. **Grant** means an account-specific permission. **Snapshot** preserves evaluation data at a workflow point. **Consolidation** brings ratings together for authorized review. **Fixture** means fictional test input. **Foreign key** connects a child record to a parent record.

### Findings from the second verification pass

- **Probationary submission.** The self-rating handler rounds each weighted KRA contribution to two decimals, sums them, averages behavioral items and passes both components and their configured percentage weights to calculateEvalTotal. Submission sets Pending Team Consolidation and a submission timestamp. Saving without submitting retains Pending Self-Rating for assigned work or Draft otherwise. The review screen labels scores Outstanding from 3.60, Very Satisfactory from 3.00, Satisfactory from 2.50, Fair from 2.00 and Unsatisfactory below 2.00. These thresholds describe the reviewed screen. See employee/self-rating.php:560–590 and employee/package-member-review.php:1029–1034.
- **Succession bench strength.** The manager page identifies departments with at least one active regular employee whose mean eligible Annual score reaches 2.60. It includes approved evaluations and imported historical results, excludes deleted or unscored evaluations, excludes Admin-linked employees and requires rank order greater than one. Two eligible scores of 2.50 and 2.70 yield 2.60 and qualify the department once. Endorsement creation separately checks for an approved evaluation. A historical score contributing to this summary does not guarantee endorsement eligibility. See manager/succession-planning.php:23–45 and includes/succession-endorsements.php:69–81.
- **Approval integrity.** The endorsement handler checks for existing Pending HR Review or Pending CEO Approval records. HR review records notes and verification of qualifications, opportunity and records. The CEO approval path locks the pending endorsement and checks current employee and position activity. The approval records the prior title and application time. Rejection records decision metadata. See includes/succession-endorsements.php:75–133.
- **Historical import.** The shared controller parses dates and ratings, maps named criteria to CSV columns and validates input rows. Its write stage begins a transaction and commits or rolls back the batch. Imported historical Annual evaluations can feed the succession bench-strength query. See includes/historical-import-controller.php:21–112 and 366–416.
- **Analytics navigation.** The manager interface contains department comparison, year-over-year chart and table updates, demographic views and organization tabs. Its year comparison is a historical series. See manager/analytics.php:375, 1236, 1553 and 1812–1824.
- **Authentication evidence.** The HR login compares the supplied password against the stored hash using password_verify at index.php:89. The HR and Employee login forms render CSRF fields. This establishes token rendering on those forms. Enforcement must be checked independently on each state-changing handler.
- **Schema extensions.** The baseline dictionary should be read alongside zLAST_annual_peer_evaluations.sql, annual_consolidation_access.sql, zLAST_notification_reminder_deliveries.sql, succession_endorsements.sql and upgrade_succession_promotion_application.sql in database/. Their presence cannot establish which upgrades ran on a deployed database.

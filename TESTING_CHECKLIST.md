# Testing Checklist — Raquel HRD Updates

Checklist ng mga features na ipapetest ayon sa [fred.txt](fred.txt), naka-group ayon sa role at module.

---

## 1. System Admin — HR Staff Add/Edit Authorization (`#1`, `#5`, `#6`)

1. Mag-login bilang **Admin** at pumunta sa **Staff Employee Access** (`admin/staff-access.php`, nasa sidebar sa ilalim ng `MANAGEMENT`).
2. **Grant Access**:
   - Pumili ng active **HR Staff** account -> i-click ang **Grant access** -> i-confirm sa modal.
   - **Expected**: Magiging `Authorized (Add & Edit Request)` ang status, may audit trail entry, at makakatanggap ng notification ang HR Staff user.
3. **Revoke Access**:
   - I-click ang **Revoke access** sa isang authorized HR Staff.
   - **Expected**: Babalik sa `View-Only` ang status at makakatanggap ng notification ang HR Staff user.

---

## 2. HR Staff — Authorized vs. View-Only (`#5`, `#6`)

### A. View-Only HR Staff (walang grant)
1. Buksan ang `staff/employees.php`:
   - **Expected**: May `View-Only Access` badge sa header.
   - **Expected**: Walang **Add Employee** button sa sidebar, mobile `More` menu, o page header.
   - **Expected**: Walang **Submit Edit Request** / **Edit** button sa action dropdown o mobile card (tanging **View Details / View Profile** lang).
2. Buksan ang `staff/view-employee.php`:
   - **Expected**: Walang **Edit Profile** button; `View-Only Access` badge ang makikita.
3. I-type nang direkta sa address bar ang `/staff/add-employee.php` o `/staff/edit-employee.php?id=1`:
   - **Expected**: Iba-block at ire-redirect pabalik sa `staff/employees.php` na may view-only warning message.

### B. Authorized HR Staff (may grant)
1. Buksan ang `staff/employees.php`:
   - **Expected**: Makikita ang **Add Employee** button sa sidebar, mobile `More` menu, at header, plus ang **Submit Edit Request** sa employee rows.
2. Buksan ang `staff/add-employee.php`:
   - **Expected**: Walang **Import via CSV** button (bawal mag-bypass via CSV), may banner na nagsasabing kailangan ng HR Manager approval, at `Submit for Manager Approval` ang submit button sa huling step.
3. Mag-fill up ng bagong employee at i-submit:
   - **Expected**: Hindi pa agad lalabas sa live Employees list; madadagdag sa pending request count at magno-notify sa active HR Managers.
4. Subukang mag-submit ulit ng parehong pangalan o Employee ID habang pending pa:
   - **Expected**: Haharangin bilang duplicate pending request.

---

## 3. HR Manager — Approval ng New Employee (`#5`)

1. Mag-login bilang **HR Manager** at pumunta sa `manager/pending-approvals.php`.
2. **Expected**: Kasama ang bagong request sa total badge count at may **New Employee Requests** tab (`?tab=additions`).
3. **Approve**:
   - I-click ang **Approve & Add Employee** (may optional note).
   - **Expected**: Malilikha ang employee sa live directory (kasama ang PDS details), mawawala sa pending list, at makakatanggap ng notification ang nag-submit na HR Staff.
4. **Reject** (sa hiwalay na test submission):
   - Maglagay ng reason at i-click ang **Reject**.
   - **Expected**: Hindi mapapasama sa live Employees table at mano-notify ang HR Staff ng rejection reason.

---

## 4. Analytics — Gender & Separations Breakdown (`#7`, `#8`, `#9`)

Buksan ang `manager/analytics.php` o `supervisor/analytics.php`:
- **`#9` Babae at Lalaki per Department**: I-check kung tugma ang Male / Female count breakdown bawat department sa employee records.
- **`#7` & `#8` Separations per Year & per Department**: I-check ang separation breakdown kung naka-group per year at per department, at hiwalay na ipinapakita ang **Terminated**, **Resigned**, at iba pang separation categories.

---

## 5. Annual Evaluation Cutoff, KRA Justification, at President Flow (`#2`, `#3`, `#10`)

1. **`#2` June 30 Annual Cutoff** (`employee/self-rating.php`):
   - I-test sa probationary vs. regularized employee: dapat nakabase sa `YYYY-06-30` annual cutoff ang eligibility para sa next-year annual evaluation.
2. **`#3` Justification per KRA** (`employee/package-member-review.php`, `employee/evaluation-history-view.php`):
   - Mag-review bilang **immediate head** ng direct subordinate: dapat **KRA items lang** (hindi non-KRA/competency items) ang may justification requirement, at kita ang saved KRA justification sa evaluation history view.
3. **`#10` President and CEO Agree / Approval Flow** (`employee/package-member-review.php`):
   - Mag-login bilang **President and CEO** at buksan ang evaluation ng direct report (hal. HR Manager self-rating).
   - **Expected**: Summary ng scores at justifications na may **Agree / Approval** action na lang ang ipapakita imbes na full itemized re-scoring form.

---

> *Note: Ang `#4` (final rating multiplication) at `#11` (hide evaluation score) ay na-confirm nang OK.*

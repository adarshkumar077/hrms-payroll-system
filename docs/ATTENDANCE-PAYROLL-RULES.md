# EITF HRMS — Attendance & Payroll Rules (approved December 2026)

These are the rules the system follows. They were agreed with the client on 16 December 2026, after the
conflicts between the client's request and the old code were flagged. Apply them in the PHP + Flutter version
(`apps/api-php`, `apps/flutter`).

**One calculation.** Daily earnings, the dashboards, the monthly payroll run, the Excel workbook, the reports
and the payslips all read their numbers from **one place**: `App\Services\Ledger\MonthLedger`. Nothing else
works out pay. As a result, Excel totals always equal payroll.

## 1. Day status and pay

| Status | Meaning | Pay for the day |
|---|---|---|
| P | Present | 100% |
| L | Present, late mark | 100% |
| WFH / OD | Work from home / on duty | 100% |
| HD | Half day (by hours, by late-mark conversion, or set by SA) | 50% |
| PL | Approved paid leave | 100% |
| ULOB | Unpaid leave / unauthorised absence | 0% |
| A | Absent | 0% |
| WO | Weekly off | 100% if paid, 0% if unpaid |
| PH / H | Holiday | 100% if paid, 0% if unpaid |

- **Daily salary** = monthly gross ÷ calendar days in the month (31 for October), rounded to 2 dp. It is shown
  only.
- **Monthly earnings** = `ROUND(gross × paidDays ÷ calendarDays, 2)`.
  - The value is rounded **once**, so full attendance pays exactly the gross.
  - `paidDays` = sum of the day pay fractions − ULOB penalty days (never below 0).
- **Days with no attendance entry:**
  1. If the day is a weekly off or holiday, it takes the calendar's status (paid or unpaid).
  2. If an approved leave covers the day, it becomes PL (paid leave type) or ULOB (unpaid leave type).
  3. A **past** working day with no entry is **A**.
  4. Today and future days are not counted yet. Days before the joining date (or after the exit date) are
     not counted, and they are unpaid.
- Where no salary is configured, pay values are `null`. The UI then shows "—", never ₹0.

## 2. Weekly offs and holidays
- Every Sunday is a weekly off, and so is **one designated Saturday per month**. By default that is the last
  Saturday. HR can move it for a month with a `LAST_SATURDAY_OVERRIDE` holiday row.
- Weekly offs and festival holidays are **paid** by default. HR/SA can mark any holiday, or a specific weekly
  off, as **unpaid** (`holidays.is_paid = false`, with `day_status = 'WO'` for a weekly off). An unpaid day
  really pays ₹0.
- Nothing becomes unpaid automatically (there is no sandwich rule).

## 3. Late marks
- The reporting time is 10:15 AM IST (setting `office.work_start`; a shift's start time overrides it).
  Checking in after that is a Late Mark.
- Within a calendar month, the **3rd, 6th, 9th…** late mark turns that day into a Half Day (50%). The count
  resets every month.
- There is **no** "4th late → ULOB" rule; it was removed.
- If SA sets a day's status by hand, that day keeps exactly the status SA chose. The late cycle never
  overwrites it (`attendance_records.status_override = true`).

## 4. ULOB rule
- ULOB days are counted over a **rolling 6 months**: from the same date 6 months back up to the day itself.
- At the **3rd** ULOB in the window, the employee and HR see a warning.
- The **4th** ULOB in the window, and every one after it, is deducted as **2 days**: the day itself plus 1
  penalty day.

## 5. Paid leave (PL)
- Nothing accrues during the first 6 completed months from the joining date.
- At the start of the 7th month, **6 PL** are credited. After that, **+1 PL** is credited every month.
  Accrual runs automatically from the scheduler. It is idempotent: it never credits twice for the same month.
- **At most 1 PL** can be approved in a calendar month. Unused PL carries forward.
- Employees apply, and HR/Admin approve or reject. An approved leave writes PL (paid) or ULOB (unpaid)
  attendance rows for its days.

## 6. Incentive
- The incentive is **₹500** (setting `incentive.amount`).
- **Eligible** when, in the month: late marks ≤ 2 (`incentive.max_late_marks` = 2), **no** half day
  (including one converted from late marks), no A and no ULOB.
- The incentive is part of earnings, and TDS applies to it.

## 7. Deductions (each shown separately)
| Deduction | Rule |
|---|---|
| PF | Per employee, on or off. When on: a fixed **₹3,600** (the employee's fixed amount if one is set). Not reduced for absences. |
| TDS | **1%** of (monthly earnings + incentive), rounded to 2 dp. The company setting `payroll.tds_base = "gross"` switches it to 1% of the configured monthly gross; that is how the client's October 2026 sheet was worked out. An employee with TDS turned off pays 0. |
| Security deposit (ESD) | Per employee, ₹500 a month. When a total target **larger than the monthly amount** is set, deductions stop once that target is reached. Otherwise they continue every month. |
| ESI / PT | Unchanged: statutory engine. These are 0 for the current staff. |
| Other | Custom deductions, loan EMI, asset damage. |

Net payable = monthly earnings + incentive + allowances/reimbursements − total deductions.

## 8. Attendance capture and editing
- Check-in and check-out each need a selfie plus GPS. Both locations are stored, and the Super Admin sees a
  Google Maps link for each.
- The **server clock** sets the punch time for employee self check-ins. A time sent by the client is ignored.
- **Auto checkout at 9 PM.**
  - The day is closed at 21:00 IST, flagged **Missing checkout**, and labelled `SYSTEM_LOGOUT`.
  - Working hours are counted only up to the shift end (18:30). No overtime is counted.
  - SA can correct the day.
- **SA/HR editing:**
  - Can set any status (P/A/HD/L/PL/ULOB/WO/PH/WFH/OD), the in/out times, late on or off, and a note.
  - Earnings and payroll update automatically.
  - Every change is audit-logged with the editor's name, the date and time, and before/after values.
  - The history is kept.
- **Lock.** Once that month's payroll run is **APPROVED or LOCKED**, attendance for the month can no longer be
  edited, by anyone. To change it, first reopen or regenerate the run.
- Employees can never edit their own attendance. They can only punch in and out.
- **Overtime** = minutes worked beyond the scheduled shift (+ the shift's overtime allowance). It is **shown
  only, not paid**: the client has not set a rate.
- **Retention.** Every night, selfies and GPS fields (coordinates, address, maps link) older than **6 months**
  are deleted. The attendance status, times and hours are kept.
- Location data and selfies are visible only to SUPER_ADMIN / HR / ADMIN, plus the employee for their own
  days.

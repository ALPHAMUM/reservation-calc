# User Acceptance Test (UAT) — Balesin Island Airfare & Calculation Breakdown

**Project:** Balesin Reservation Rate Calculator &nbsp;|&nbsp; **Date:** November 25, 2026 &nbsp;|&nbsp; **Tester:** ___________________

---

## 1. Quick Rate Reference (Rounded Whole Numbers)
- **Schedule:** **Weekday (`WD`)** = `Sun–Thu` &nbsp;|&nbsp; **Weekend (`WE`)** = `Fri–Sat`
- **Sectoral Base (Per Leg, Non-VAT):** Manila (`MNL ⇄ BSI`) = **₱8,482** &nbsp;|&nbsp; Clark (`CRK ⇄ BSI`) = **₱7,589`
- **AOF (w/ 12% VAT):** Guest = **₱2,500** (`₱2,232` Non-VAT; `₱1,786` SC/PWD) &nbsp;|&nbsp; Member = **₱2,200** (`₱1,964` Non-VAT; `₱1,571` SC/PWD)

| Category | Discount | Manila Per Leg | Manila RT (w/ VAT) | Clark Per Leg | Clark RT (w/ VAT) |
| :--- | :---: | :---: | :---: | :---: | :---: |
| **Guest — Weekend (`Fri–Sat`)** | 20% | ₱6,786 | **₱15,200** | ₱6,071 | **₱13,600** |
| **Guest — Weekday (`Sun–Thu`)** | 30% | ₱5,937 | **₱13,300** | ₱5,312 / ₱5,313 | **₱11,900** |
| **Member — Weekend (`Fri–Sat`)** | 40% | ₱5,089 | **₱11,400** | ₱4,554 | **₱10,200** |
| **Member — Weekday (`Sun–Thu`)** | 50% | ₱4,241 | **₱9,500** | ₱3,795 | **₱8,500** |
| **Senior / PWD (VAT Exempt)** | 20% | ₱6,786 | **₱13,571** | ₱6,071 | **₱12,143** |

---

## 2. UAT Checklist

| # | Feature / Scenario | What to Check | Expected Result | Pass / Fail |
| :-: | :--- | :--- | :--- | :---: |
| **1** | **Setup — Whole-Number Airfare & AOF** | Open `/setup` → **Balesin Island**. Check Base Airfare, Sectoral Rates, and AOF. | • All amounts are whole numbers (no decimals).<br>• Weekday rule is **Sun–Thu** (+10% discount); Weekend is **Fri–Sat**.<br>• AOF defaults to **₱2,500 (Guest)** and **₱2,200 (Member)**. | [ ] Pass<br>[ ] Fail |
| **2** | **Per-Leg Airfare via `arrPort` & `depPort`** | Open **Detailed Records** for a reservation with `arrPort` / `depPort` (`Manila` or `Clark`). | • **Both ports set:** Calculates Leg 1 + Leg 2.<br>• **Only 1 port set:** Calculates only that 1 leg.<br>• **Both ports empty (`""`):** Airfare is **blank / ₱0**. | [ ] Pass<br>[ ] Fail |
| **3** | **Detailed Records — Airfare (Per Leg) Column** | Check the **Airfare (Per Leg)** column next to **Occupant** in Detailed Records. | • Shows total Airfare and per-leg pills (e.g. `✈️ MNL - BSI (WD) ₱5,937`).<br>• Cell is blank when both `arrPort` and `depPort` are empty. | [ ] Pass<br>[ ] Fail |
| **4** | **SC / PWD Override Toggle** | Click an occupant's **SC / PWD** button and switch between `Airfare Only`, `Both SC`, and `Regular`. | • Per-leg airfare, AOF, and Total Rate immediately update to 20% off + VAT Exempt (or back to Regular). | [ ] Pass<br>[ ] Fail |
| **5** | **Calculation Breakdown Modal** | Click the info (`i`) button next to an occupant's **Total Rate**. | • Shows **Sectoral Pricing** row with active route (`MNL - BSI • BSI - MNL`) and leg amounts.<br>• Hidden if both `arrPort` and `depPort` are empty. | [ ] Pass<br>[ ] Fail |
| **6** | **Print Breakdown & Print All Occupants** | Inside Calculation Breakdown, click **Print Breakdown** and **Print All Occupants** (to the right of the occupant name). | • **Print Breakdown** prints the current occupant's full breakdown.<br>• **Print All Occupants** prints all occupants plus a Grand Total Summary table. | [ ] Pass<br>[ ] Fail |

---

## 3. Sign-Off

**Approved By:** ___________________________ &nbsp;&nbsp;&nbsp; **Signature:** ___________________________ &nbsp;&nbsp;&nbsp; **Date:** _______________

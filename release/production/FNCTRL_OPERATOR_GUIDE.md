# fnCtrl — operator guide

For office and warehouse staff who create shipments, print documents and load trucks. What you can see depends on
your role and on the licence; ask your administrator if a menu item described here is missing.

## 1. Signing in

- Open the company's fnCtrl address in a browser. Sign in with your login and password.
- At your first sign-in you choose a new password (at least 10 characters, letters and digits).
- If two-step verification is on for your account, enter the 6-digit code from your authenticator app. Tick
  "remember this computer" only on a computer that only you use (30 days).
- You are signed out after a period without activity (a countdown is shown). Your work in a form is kept only until
  you leave the page.
- Forgot your password? Use "Forgot password?" on the login page when your company has e-mail set up; otherwise ask
  your administrator.
- Language (English, Português, Nederlands) and theme (light, dark, automatic) are in your user menu. CMRs and
  labels are always printed in English.

## 2. The shipment in short

A **shipment** has one SH number (for example `AW2612-0001`), a consignee, one or more references (CRN or PO),
a number of pallets, cartons and weights. Saving it prints a **CMR** (consignment note) and one **pallet label** per
pallet. Each label has a QR code that is checked when the pallet is scanned onto the truck.

| Status | Meaning |
|---|---|
| Printed / Pending | Created and printed, not loaded yet. |
| Printed / Loaded | Loading confirmed. Cannot be corrected anymore. |
| Cancelled | Cancelled with a reason. The SH number and its references stay reserved forever. |

## 3. Create a shipment (New CMR)

1. Menu **New CMR**.
2. Start typing the customer name and pick the customer. The address is copied into this shipment; you can change it
   for this shipment only, or save it as a new customer. Street, postcode/city and country are required.
3. Enter the references (up to 10). The SH number preview updates while you type. A reference that already belongs
   to another shipment is refused, with the SH it belongs to.
4. Enter pallets, cartons, gross weight (net weight optional), goods description, planned carrier and up to 4
   instruction lines.
5. Optional: planned pickup date, driver and truck/trailer plates (shown on Outbound, not printed on the CMR).
6. Press **Save and print**. The print page offers the CMR, the labels or both. Use the printer and paper chosen by
   your administrator in Page setup.

Clicking twice or losing the connection does not create a second shipment.

### Incoming orders

When another system sends orders through the API, they wait in **Incoming orders** (link on the Shipments page).
"Check and print" opens the order in New CMR with the data filled in; check it and save. "Reject" sends your reason
back to the other system.

## 4. Find, reprint, correct or cancel

- **Shipments** lists every shipment with search and filters; **global search** (top bar) also finds references,
  customers and carriers.
- Open a shipment to see its data, pallets, scan status and history.
- **Reprint**: from the shipment or the Shipments list (within the reprint window, default 90 days).
- **Correct** (pending shipments only): change the data and save. A change to a printed field creates a new
  revision with today's CMR date; reprint the CMR. A change limited to planned pickup, driver or plates is saved
  without a new revision. Loaded and cancelled shipments cannot be corrected.
- **Cancel**: give a reason (at least a few words). A loaded shipment can only be cancelled by an administrator.

## 5. Loading (Outbound and scanning)

1. Menu **Outbound** (page "Outbound loading") lists the pending shipments. The **Loading** column shows each
   shipment's state (Not started, In progress · x/y, Ready to confirm, No pallets to scan) and the next action.
2. One shipment: press **Start loading** (or **Continue loading**) on its row. Several shipments on one truck: tick
   them under **Load together** (or tick the header box to select all) and press the main button in the bar at the
   bottom of the screen: **Start loading selected shipments (n)**, **Continue loading selected shipments (n)**, or
   **Confirm selected loading (n)** when every pallet is already scanned. Up to 30 shipments can be loaded together.
3. The scan page shows the two steps (1 Scan pallets, 2 Confirm loading) and, for several shipments, the progress of
   each one. Scan each pallet label with the phone camera or the handheld scanner. Every message names the shipment.

| Result | Meaning | What to do |
|---|---|---|
| Green ✓ | Correct pallet, recorded. | Load it. |
| Already scanned | This pallet was scanned before. | Nothing; it is not counted twice. |
| Red **DO NOT LOAD** with sound and vibration | The pallet belongs to another shipment (shown on screen). | Put it aside and tell your team leader. |
| Red message (invalid, unknown, void, not pending) | The code is not a valid label of a pending shipment (for example a cancelled shipment). | Check the label; reprint if damaged. |

4. When all pallets are scanned, **Confirm loading**: carrier, truck plate, notes and the loading time (now by default;
   not more than 7 days back and not before the CMR was printed).
5. Several shipments loaded together are confirmed together, and only when every pallet of every shipment is
   scanned: until then the confirmation is locked and lists what is still missing.
6. **Stop and reset scans** puts the scanned pallets back to "missing" (for several shipments: all their scans,
   including scans made earlier). The shipments stay waiting for loading; the scans stay in the history.
7. Loaded by mistake? **Revert loading** with a reason (needs the confirm permission).

If the network drops while scanning, the scans wait in the browser and are sent when the connection returns, but only
for the same signed-in user. Do not sign out with scans waiting.

Typing a pallet code by hand needs the "manual entry" permission and the full code; a pallet number alone is not
accepted.

## 6. Proof of delivery (when your company uses it)

The CMR can carry a QR code that the receiver opens on a phone. The receiver confirms delivery (or refusal) with a
name, signature and optional photos. The shipment then shows Delivered or Refused. A link can be answered once.

## 7. Customers and carriers

- **Customers**: add, edit, search, import/export CSV (with permission). Incomplete or doubtful addresses go to the
  review queue, handled by an administrator.
- **Carriers**: add, edit, search, import/export CSV.

## 8. History

**History** shows who did what and when, for every shipment, customer, carrier and setting change. It cannot be
changed or deleted. Address and contact fields are masked in the list.

## 9. Common messages

| Message | Meaning |
|---|---|
| "Reference already belongs to SH …" | Use another reference or open that shipment. |
| "No changes to save" | You saved a correction without changing anything. |
| "Your session form expired. Reload the page and try again." | The form was open too long or you signed in again in another tab. Reload and repeat. |
| "Not possible while fnCtrl is read-only (licence)." | The licence is in read-only state. You can view, search, reprint and export; ask your administrator. |
| "DO NOT LOAD" | Wrong pallet for this truck. Do not load it. |
| Camera does not start | Allow camera access for the site in the browser; the scan page must be opened over HTTPS. |

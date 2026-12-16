# Call center setup

Phone orders are requests until a branch accepts them. Accepting creates a normal unpaid kitchen order. Drivers are restaurant staff with the Driver permission. They sign in on the live site. The branch assigns deliveries and cooks the food on its own terminal.

Deploylogics (the ERP) and the live POS share the user database. Branches download people from live. They do not upload people.

## Who works where

| Person | Where they sign in | What they do |
|---|---|---|
| Call-center agent | Live site | Takes the phone order and saves a request for one branch |
| Branch staff | That shop's terminal | Sees Call requests, accepts or rejects, assigns a driver |
| Kitchen | That shop's terminal | Uses the existing Order Ready button |
| Driver | Live site | Marks available, picked up, handed over, and back at branch |

A shop terminal sets `LIVE_SERVER_API_URL` to the live API, so My deliveries there only shows the synced status. The buttons I am available, Picked up, Handed over, and Back at branch are on the live site. On the live server set `LIVE_SERVER_API_URL=` with nothing after the equals sign. If the line is missing, the app uses the old default `https://malikalpizza.royalerp.net/api/v1`, hides those buttons, and tries to sync with that old host.

## Branch identity

Each shop terminal's `BRANCH_ID` in `.env` must be that shop's id in `tbl_soft_branch`. Mussana is 5. Salalah is 6. A head-office number such as 19 is not a shop: it has no branch row, the footer shows "No-branch-found", and shop staff stored as branch 5 cannot sign in.

Sign-in on a terminal allows an employee only when `restaurant_id` or `branch_id` on the user equals that terminal's `BRANCH_ID`. The ERP user form sets both of those from Default Branch.

`BRANCH_ID` is also stamped into new order ids (`7` + two-digit branch + 10 random digits). Two computers that both use branch 5 share that number range. A test computer set to 5 must not push orders to the real live server.

After changing `BRANCH_ID`, restart the app.

## Install, in this order

Do this on the live server before any shop with the new code starts its order sync. The order upload now sends `call_center_order` and `driver_assigned_at`. If those columns are missing on live, the normal order sync fails for every order.

1. Deploy this POS code to the live server.
2. On live, set `LIVE_SERVER_API_URL=` with an empty value, then run `php artisan config:clear`. A missing line still uses the old royalerp address.
3. On live, run `php artisan call-center:install`.
4. Confirm the `global_id_reservations` table exists (migration `2026_11_25_000001`). Order ids cannot be created without it.
5. Deploy the same POS code to each shop terminal.
6. On each shop, set `BRANCH_ID` to that shop and set `LIVE_SERVER_API_URL` to `https://malekalpizza.sufratalmalek.com/api/v1`.
7. On each shop, run `php artisan call-center:install`.
8. Deploy the ERP change that adds Call Center, Call Center Settings, and Driver to the role screen (`deploylogics` `RoleController` vendor-module list).
9. Confirm Windows Task Scheduler (or cron) runs `php artisan schedule:run` every minute on live and on every shop. Nothing syncs if the scheduler is stopped.

The installer adds call-center tables, driver tables, `orders.call_center_order`, `orders.driver_employee_id`, `orders.driver_picked_at`, `orders.driver_handed_at`, `orders.driver_assigned_at`, and the push flags. It is safe to run more than once.

`order_requests` still has old unused columns (`driver_picked_at`, `driver_delivered_at`, `driver_back_at`, `driver_trip`). Leave them. Driver state lives on `orders` and `driver_availability`.

## Roles and people (ERP)

Create roles in Deploylogics, on the Roles screen, not in the POS employee-role screen.

The Vendor Module Permissions block is the POS permission list. It is stored in `employee_roles.modules` on a row with the same id and an empty `restaurant_id`. The POS reads that list on sign-in.

- Call-center agent: tick **Call Center**. Tick **Call Center Settings** only for someone who may edit zones and minutes.
- Driver: tick **Driver** only. A driver with extra POS modules still only gets the driver menu when they are a vendor employee. The restaurant owner always passes module checks, but the driver pages refuse the owner.

Then create the person in Deploylogics, User Account:

- Default Branch is the shop. That sets `branch_id` and `restaurant_id`.
- Choose the ERP role created above. The user form's role list is the ERP `roles` table. A role that exists only in the POS (`employee_roles.restaurant_id` filled in) does not appear there.
- The POS password is the ERP account password (the hashed `password` field).

Shop terminals copy users down from live. The employee list **Sync Employees** button, and a job every four hours, call live `employees-users/get-data`. That copy includes every updated user. The terminal still only lets its own branch sign in. Password changes made on a terminal are the only employee data that goes back up.

Do not create drivers or agents with the POS Add Employee screen for a real shop. That screen has no branch list. A role created there is tied to one restaurant and the ERP role screen will not show it.

## Call-center settings

On the live site, as a user with Call Center Settings:

- Preparation minutes. Default 20. This is the quote for one kitchen slot.
- Handover minutes. Default 5. Used for delivery only.
- One zone per area the branch delivers to, with that area's drive minutes.

The quote told to the customer:

- The kitchen is treated as one slot at a time, for the quote only. The real kitchen starts every accepted order as cooking immediately, and several orders can cook together.
- Takeaway and dine-in finish when the food is ready. No address, zone, fee, drive, or driver wait.
- Delivery adds this zone's drive minutes and the handover minutes. Orders for the same zone that are still at the branch share one trip. A different zone is a separate trip. An order with no zone is not grouped.
- The quote uses the on-duty driver who is free soonest. A driver who has picked up and has not pressed Back at branch is out. Their drive back delays the next trip. It is not added to this customer's time.
- If nobody is on duty, the quote is still kitchen + drive + handover, and the screen says that no driver is on duty. The quote does not assign a driver.
- The map pin is optional.

Pending requests are not in the queue. An accepted request counts once, through its kitchen order.

## A phone order

The agent uses the live POS (`/restaurant-panel/pos/new`), not the branch inbox. They cannot place or pay a normal POS order.

They choose takeaway, dine-in, or delivery, then the branch. The order date shown to the agent is today's date in `Asia/Muscat` (or `APP_TIMEZONE`). It is not the branch session date.

For delivery they enter the address, zone, and fee. Those fields stay hidden for takeaway and dine-in. Saving the request notifies that branch.

The agent can move a still-pending request to another branch, or cancel it. Each shop pulls its own pending requests about once a minute. If live moves a request away, the old shop drops its local pending copy. An accepted or rejected copy on the shop is left alone until that outcome has been pushed.

On the shop, Call requests is in the sidebar and on the All and Unpaid order screens (header button). The button uses the same permission as the menu: call center is enabled, the person is not an agent, and they have kitchen orders or the order module. The badge counts pending and rejected. It rings about three times when new pending requests arrive, then stays quiet. The bell stays highlighted until the pending count is zero. New orders use the existing order sound, once. The kitchen sound is unchanged.

Accept builds the same order as POS place order. The order starts as cooking, unpaid, with no shift and no session. `call_center_order` is Y. The order number uses the existing serial: shop id (3 digits), day of year (3 digits), daily sequence (3 digits), for example `005-328-001`. Do not change how that serial is built.

The Accepted tab on the branch shows that serial as a link to the order. The agent must not be shown the serial. Accepted requests on the agent screen default to the last 24 hours. Pending and rejected stay until they are handled.

Reject stores the reason and sends that outcome to live. Live applies accept or reject only while the live request is still pending. If the agent already moved or cancelled it, the shop cancels the kitchen order it just created, unless the driver has already picked it up.

Kitchen presses the existing Order Ready button. That is the only ready control. For a call-center order it also stamps `order_requests.ready_at`. The usual live-only WhatsApp on Order Ready is unchanged. There is no extra WhatsApp and no kitchen ticket at accept.

## Deliveries

The branch assigns a driver from All or Unpaid, with the bike button on a delivery row, before pickup. Takeaway and dine-in have no assign button. The older delivery-man popup on the order page stays as it is. It is a different staff list.

A driver appears in that dialog only after they press I am available on the live site. Available is off until they do that. Turning it off hides them from new assignments. Orders already assigned stay with them.

Busy is a badge, not a block. They are busy from Picked up until Back at branch. Handed over does not clear Busy, because they are still out. The branch can assign more orders to a busy driver.

On the live site the driver sees orders assigned to them for this branch's business date that are not closed by Back at branch:

1. Picked up, only after the kitchen order is ready.
2. Handed over, only after pickup.
3. Back at branch, once every picked-up order on this trip is handed over. That clears Busy. Orders that were assigned but not picked up stay for the next trip.

Assignment is stored on the order (`driver_employee_id`, `driver_assigned_at`) and pushed to live with the normal order sync. Picked up, handed over, back at branch, and the available flag are written on live and pulled down. The shop download must not change `driver_employee_id`. The order upload must not send `driver_picked_at` or `driver_handed_at`, or a later kitchen sync would wipe the driver's status. The upload does send `call_center_order`.

Availability changes and delivery steps are logged (`driver_availability_logs`, `driver_order_logs`). There is no screen to browse those logs.

## Sync, one writer per field

Shops pull and push about once a minute, together with the existing order sync.

| Data | Writer | Direction |
|---|---|---|
| Pending request: customer, items, branch, and for delivery the address, zone, and fee | Live (the agent) | Live down to that shop |
| Accept, reject, and the kitchen order | Shop | Shop up to live |
| `orders.driver_employee_id` and assignment logs | Shop | Shop up to live |
| Available, picked up, handed over, back at branch | Live (the driver) | Live down to the shop |

Zones and quoted minutes are stored on the request, so they do not need their own sync.

Live applies an accept or reject only while that request is still pending. A shop applies a downloaded request only while its local copy is still pending.

## Day-to-day check

1. In the ERP, the Driver role shows Driver ticked, and the agent's role shows Call Center ticked.
2. The driver and the agent exist in User Account with the correct Default Branch.
3. The driver signs in on the live site, opens My deliveries, and presses I am available.
4. Within about a minute the shop's My deliveries page shows Available. It still has no action buttons.
5. The agent saves a delivery request for that shop. The shop's Call requests button shows it without a refresh.
6. The shop accepts. The order appears on Cooking with the usual serial, and on All / Unpaid.
7. The shop assigns the driver. The driver sees the order on the live site.
8. Kitchen presses Order Ready. The driver presses Picked up, then Handed over, then Back at branch.
9. The shop shows those statuses after the next sync. Busy clears only on Back at branch.

## This computer is the head-office terminal

Use it as branch 19, the branch side of a sync test. The live site is `https://malekalpizza.sufratalmalek.com`. `BRANCH_ID=19` and `APP_MODE=local`. Set `LIVE_SERVER_API_URL=https://malekalpizza.sufratalmalek.com/api/v1`. Leaving it unset sends sync to the old royalerp host.

This database has no `tbl_soft_branch` row for 19. The agent can send a request only to a branch that exists. Confirm branch 19 exists on live before the test. If it does not, add Head Office there first. This terminal pulls requests whose restaurant id is 19.

Create the Driver role, the Call Center role, the driver, and the agent in the live ERP, with Default Branch 19 for anyone who must sign in on this terminal. A person created only in the local ERP is not on live, and this terminal will not upload them.

Do not let this computer sync orders until live has run `php artisan call-center:install`. Until those columns exist, the order upload fails.

On the live server, after the new code is there:

```sh
php artisan call-center:install
php artisan schedule:run
```

Confirm the live `.env` has `LIVE_SERVER_API_URL=` with an empty value, then `php artisan config:clear`, so drivers see I am available, Picked up, Handed over, and Back at branch. Then run the day-to-day check. The agent and the driver use the live site. This computer accepts the request and assigns the driver.

## Leave these alone

- Do not change the order serial builder. Live orders already use shop, day-of-year, and daily sequence.
- Do not add a second Ready button.
- Do not make accepted call-center orders start as pending. POS orders start as cooking, and accept uses that same path.
- Do not require a map pin.
- Do not show the order serial to the call-center agent.
- Do not remove the Call requests sidebar unless that is a separate request. The order-list button uses the same permission.
- The old delivery-man module is separate from this driver. Do not replace it.

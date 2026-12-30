# Venue Management — Project Planning Notes

## Project Overview
New Google Apps Script project: **Venue Management**.
- Script ID: `1A_NU4VjGQ1UE5pU--m9d3ZuxJ7SBs0TGRKXFP5q4JjvrQXLYGMRrab8j`
- Final project files must be stored in the direct root: `C:\xampp\htdocs\openwa.test\sarjak\Codex_DEV`
- Current focus: **Login + Users Dashboard management & functionality**.

## Reference Folders
1. **`Hall Management`** — The reference project to adopt (functionality + UI/UX). Source of truth for what to build.
2. **`Rental Property`** — Dashboard type, layout, functionality, and UI/UX to reuse. Also provides the color code scheme to apply to the user dashboard, while keeping Hall Management's color scheme for the Hall Management part.

## Assets / Branding
- Icons & Logos URLs are documented in `Hall Management/Images & Icon.txt` (Sarjak logo, circle icon, square icon, location gif, etc.). Replace all icons/logos/URLs in the new project with these.
- Brand: Sarjak Farm — Venue Manager (Codex Code - codexclone.dev).

## User Roles (RBAC)
- **Admin** — Full access of entire Project.
- **Manager** — Operations access (add expenses, take advances, update, add inventory, etc.) but NO access to Company Setup / Main Details / Rates.
- **Partner** — Decorator / Sound / Lights / Catering / in-house user. Access to Party Dates and their requirements (if specified) and understanding of packages the venue provides.
- **Booking Manager** — Access to Bookings + availability date search (NOT Party Name). Can Book, take advances, add/edit requirements.
- **Booking User** — The party who books the venue for a specific day. Details identical to Hall Management's "Guest Booking / Booking User" portal.

## Color Scheme
- User Dashboard uses Hall Management green theme: `#075e54` / `#128c7e` / `#25d366`.
- Hall Management UI keeps its own green scheme.

## Notes
- Hall Management `ROLE_TABS` currently defines: Admin, Manager, Guest Booking, Booking User.
- New project must add: Partner, Booking Manager (in addition to Admin, Manager, Booking User).
- Permission matrix (RBAC) needs to be extended for the new roles.
- Partner & Booking Manager are Admin-created only (hidden from public sign-up).
- App title: "Venue Management".
- Work in progress: Login + Users Dashboard. Other modules (bookings, payments, expenses, decor, etc.) to follow.
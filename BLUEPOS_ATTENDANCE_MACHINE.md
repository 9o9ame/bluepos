# BluePOS Attendance Machine — tenant local gateway

This branch builds on the platform integrations foundation. **Two new tables only**: `attendance_devices` (branch-scoped configuration, small validated employee mapping JSON, hashed pairing token and status) and `attendance_events` (deduplicated immutable normalized events, existing membership FK). Reuses plans, tenant overrides, memberships, roles and audit. Does not alter POS security-device enrollment, capture biometric templates/photos, calculate salaries, or delete historical events.

## Tenant enablement
1. Super Admin → Plans → select plan → Features: enable **Attendance machine**, or Super Admin → Tenants → select tenant → Features: enable it for that tenant.
2. Tenant → Administration → Roles: grant `attendance.view` and optional `attendance.manage`. Owner/Admin retain normal authorized role privileges. Sign out/in or refresh session after entitlement changes.
3. Tenant → **Administration → Attendance Machine**: select correct branch, Add Device, enter machine LAN IP/hostname, model, port and protocol. Map employee membership to the literal employee ID stored on the machine. Unknown IDs remain identifiable but unmapped; no guessing names, no historical reassignment.
4. Select **Gateway Setup** and copy the one-time private config. Rotating or revoking the token stops the old gateway; disabling the feature, subscription or machine stops event ingestion. Changing machine host/port/protocol invalidates pairing. Do not paste credentials or pairing token in chat, Git, or support screenshots.

## Windows local gateway (Laragon, PHP CLI)
Only on a PC connected to the same network as the configured Hikvision terminal. The machine username/password remain in the local file; never transmitted to BluePOS. Use HTTPS to BluePOS except local localhost testing. Hardware password and token are write-only and should be kept private.

```powershell
cd C:\laragon\www\bluepos
git fetch origin
git switch feature/attendance-machine
git pull --ff-only origin feature/attendance-machine

cd C:\laragon\www\bluepos\backend
php artisan bluepos:migrate-safe

cd C:\laragon\www\bluepos\frontend
npm run typecheck
npm run build
```

After creating/pairing a device in the browser, save the copied JSON config outside the project:
```powershell
cd C:\laragon\www\bluepos\tools\attendance-gateway
New-Item -ItemType Directory -Path C:\laragon\bluepos-attendance-gateway -Force | Out-Null
notepad C:\laragon\bluepos-attendance-gateway\office-config.json
```
Paste generated JSON. Enter machine username and password. For local development choose actual running local BluePOS server URL (the Vite dev host proxy works if running; otherwise Laravel backend local URL). For a real deployed tenant use exact HTTPS BluePOS URL. Default starts at gateway launch; to deliberately import earlier records set `start_at` to the required ISO timestamp with explicit timezone. Optional `poll_seconds` defaults to 30. HTTPS device with private CA requires `machine_ca_file` pointing to its trusted CA file; do not disable TLS verification.

```powershell
cd C:\laragon\www\bluepos\tools\attendance-gateway
php .\test-fixture.php
php .\sync.php C:\laragon\bluepos-attendance-gateway\office-config.json --once
```
After successful connection and a real mapped employee scan, start continuous sync:
```powershell
cd C:\laragon\www\bluepos\tools\attendance-gateway
php .\sync.php C:\laragon\bluepos-attendance-gateway\office-config.json
```
Keep this process running on the LAN PC. The gateway reads device info and serial, uses Hikvision Digest ISAPI access-event search, accepts documented success-event major/minor values only, preserves provided employee IDs and timezone-aware timestamps, maps explicit CheckIn/CheckOut only (otherwise Unknown), and retries the same window until the server acknowledges every record. The cursor is private, persisted outside Git, with small overlap and server dedupe. Never forward failed authentication events as employee attendance. [Official Hikvision event codes](https://open.hikvision.com/hardware/structures/NET_DVR_ACS_ALARM_INFO.html).

## Verification and limitations
- Offline loopback gateway test passed (Digest challenge, acknowledged event replay, rejected batch retained cursor, no credential output).
- Fixture tests validate event normalization, explicit IN/OUT/Unknown, correct timezone conversion, failed verification rejection, missing/invalid source evidence rejection.
- PostgreSQL integration tests exercise tenant/plan authorization, correct branch identity mapping, pairing and revocation, device serial mismatch, duplicate replay and conflicting events, read-only RBAC, cross-tenant isolation and immutable historical mapping. No real device or production credentials used.
- Local gateway code is an ISAPI implementation intended for compatible Hikvision access terminals; physical acceptance with a real supported model/firmware is mandatory. Check actual device connection status and one real employee event in BluePOS, compare it to the terminal event log, and verify restart/replay creates no duplicates. Unknown direction is deliberate if the device does not supply attendance status. Cloud push, schedules, shift/payroll attendance reports, remote device commands and supported model-specific acceptance are not part of this slice; do not claim them complete.

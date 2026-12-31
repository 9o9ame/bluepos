# BluePOS Attendance Machine — UI-managed setup

Uses two attendance tables only: `attendance_devices` and `attendance_events`. Machine credentials are encrypted and stored in the existing attendance device row; employee mappings, normalized attendance events, and existing tenant plan/role grants are reused. No new attendance table, no biometric template/raw photo storage.

## Update the local project after the main merge
```powershell
cd C:\laragon\www\bluepos
if (git status --porcelain) { throw 'Local changes found' }
git fetch origin
git switch main
git pull --ff-only origin main
cd C:\laragon\www\bluepos\backend
php artisan bluepos:migrate-safe
```

Ordinary local updates do not require a repeated frontend build; run the production build at approved deployment time. Attendance/service UI redesign and physical acceptance are currently on hold.

## Super Admin
1. Open **Plans → Create or View/Edit Plan → Included Services**, select Attendance Machine, or **Tenants → tenant → Services / Access → Edit access** to Allow/Disable/Use Plan with a reason.
2. **Settings → Service Integrations** manages encrypted provider settings. The platform does not need tenant machine credentials.
3. Tenant must refresh its session through **Administration → Available Services → Refresh access** after access changes; grant appropriate `attendance.view` and `attendance.manage` tenant roles.

## Tenant — local Laragon installation
1. **Administration → Attendance Machine → Add Device**. Set device name, Hikvision vendor/model, connection type, actual machine LAN IPv4 address, port, ISAPI HTTP/HTTPS, machine username and password; Save Device. Password is write-only and never displayed after saving; leave existing credentials blank to retain them. Changing network settings requires re-entering credentials and revokes old pairing.
2. Select the saved device and click **Test Connection**. This reads model and serial from the actual machine. Local direct connections are available only on an APP_ENV=local deployment with a loopback web request, private IPv4 address and supported HTTP/HTTPS port; no server-side probing of tenant LANs on hosted deployments.
3. **Map Employee**: choose actual employee and enter their exact stored machine ID, then Save Mapping.
4. Make a physical scan and click **Local Attendance Sync**. A bounded read imports recent events, retains a cursor after a complete successful window, deduplicates records against both gateway and cloud push, and never guesses check-in/out. Refresh attendance events. No terminal username/password or JSON file is needed.

## Hosted tenant — optional local gateway
For private LANs, a hosted BluePOS instance cannot directly reach machines. If HTTPS Cloud Push is unavailable, click Gateway Setup in Attendance Machine and download the private pairing JSON. On the PC connected to the machine, double-click `C:\laragon\www\bluepos\tools\attendance-gateway\Start-Attendance-Gateway.cmd`, choose the downloaded file and leave the gateway running. It obtains the configured credentials through an authenticated, individually scoped gateway endpoint over HTTPS (or local loopback); the downloaded JSON contains no machine password. Keep the token private. No terminal entry of credentials. Consult the physical machine's actual firmware, trust valid certificates and avoid exposing its LAN HTTP endpoint.

## Direct Cloud Push (HTTP Listening, opt-in)
Hikvision DS-K1T320 Series manual documents HTTP Listening destination domain/IP, URL, port and HTTP/HTTPS. BlueMarketing's existing receiver reference uses a random token in the URL path because device custom auth headers cannot be assumed. BluePOS supports this as a separate, revocable machine pairing. It does not claim universal firmware support or live physical verification.

**Before enabling the receiver**, configure a valid public HTTPS endpoint and redact the full /api/attendance-cloud/... path from access/error logs, reverse proxy/WAF/monitoring traces and request captures; the URL is a bearer credential. Use ingress request limits (2 MiB multipart, 64 KiB event text); never retain images/biometrics. Confirm logging and TLS first; then set ATTENDANCE_CLOUD_PUSH_ENABLED=true and refresh Laravel config. Default is disabled. Do not use public HTTP. Configure trusted proxies to preserve HTTPS detection.

In Administration → Attendance Machine → Cloud Push Setup, enter the actual machine serial (must match the verified local gateway if already paired). Generate/rotate the secret path, copy once, set Hikvision HTTP Listening domain, HTTPS port and exact URL path, then scan a mapped employee. Refresh to check last received/status and attendance events. Revoke stops the old token immediately. Cloud notification status does not claim local gateway connectivity. Do not change working local gateway configuration to test cloud push without confirming the actual device.

Only active AccessControllerEvent notifications with documented successful access codes, exact employee ID, reliable numeric event sequence, and timezone-aware dateTime create attendance event rows. Unsupported formats are refused; non-attendance status notifications create no rows. JSON or multipart event_log JSON accepted. XML, unknown firmware fields, automatic historical cloud backfill, and actual physical transport remain unverified. No raw payload/photos retained, no separate receipt table. Local and cloud use the same event key when device serial and event evidence agree; conflicting evidence is rejected, not overwritten.

## Verification
Automated tests cover encryption and write-only device settings, tenant/branch permissions, scoped gateway, local ISAPI connection/sync with a mocked device, event identity and deduplication, and cloud opt-in. Real local machine connectivity and a physical scan still require acceptance. Cloud push also requires real HTTPS firmware/transport verification and log redaction. Never claim an unsuccessful connection as online.

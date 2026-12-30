# BluePOS platform integrations and attendance milestones

Owner decision (2026-12-30): use BlueMarketing as a **functional reference only**. BluePOS UI follows `PROJECT_UI_DESIGN_SYSTEM.md`, the existing React platform shell, shared grid/buttons/select/modal, and existing RBAC. Avoid unnecessary tables: reuse the existing plan feature, tenant override, membership/role and audit tables.

## A. Platform configuration and entitlement foundation
- Super Admin → Service Integrations: masked, write-only provider fields saved to an encrypted Laravel database column; separate Configure, Test Connection, Enable/Disable. Never read credential values back in frontend or audit, expose through tenant APIs, or store in localStorage. Recent platform MFA and dedicated view/manage permissions required.
- One new table: `platform_service_integrations`, one active configuration per service, provider and credentials in a single encrypted array. Updating a key/provider invalidates previous verification; disabling does not decrypt credentials. Platform login/bootstrap/MFA configuration is not modified.
- Existing Plans feature editor and Tenants → Features overrides can grant service features (default off for all default plans until operator enables). Existing RBAC controls `integrations.<service>.use`, `attendance.view`, `attendance.manage`. Tenant override supersedes plan entitlement, but never global enablement or user permission. A disabled or expired subscription fails closed.
- API `GET /api/settings/service-integrations` only returns status metadata for the active tenant's entitled and permitted services. Actual adapter calls must use `ServiceIntegrationAccess` server-side. Do not pass decrypted credentials into job payloads, responses or logs.
- AI provider connection probes support OpenAI, Groq and Gemini model-list endpoints, with no generated content, fixed hosts, no redirects, strict timeouts and sanitized outcomes. Developer tests use fake responses only. Reference: [OpenAI models](https://developers.openai.com/api/reference/resources/models/methods/list), [Groq models](https://console.groq.com/docs/models), [Gemini models](https://ai.google.dev/api/models).
- SMTP, Twilio, Pusher, WhatsApp, reCAPTCHA credentials may be securely saved, but are intentionally **not enabled** before their real provider-specific connection validators are implemented. No fake success. Verified platform AI credentials establish connection only: no tenant AI chat/inference workflow exists in this slice.
- Before a workflow sends a paid API call, establish tenant/user allowance and budget controls, endpoint-specific permissions, audit without content/secrets, and revocation checks even inside async workers. WhatsApp requires an explicitly assigned tenant sender identity and template/consent safeguards; never send another tenant's ledger or use an unassigned number. Login reCAPTCHA/security is not made optional or controlled by marketing entitlements.

## B. Tenant attendance module
- Super Admin allows Attendance Machine through subscription plan or tenant override. Tenant roles grant view/manage. Hide navigation and enforce API checks, including device/gateway ingestion, when entitlement disabled. Platform users never manage tenant biometric credentials or POS terminal approvals as a side effect.
- Tenant Settings → Attendance Machine: tenant/branch-owned machine records with encrypted settings/one-time gateway pairing credentials, device status, employee ID mapping to existing memberships, and immutable attendance logs. Keep authentication devices distinct from attendance hardware. No biometric templates, face images or fingerprint samples in ERP.
- Prefer two tables (device config with small branch-scoped mapping JSON; normalized immutable attendance event rows with tenant/branch/membership foreign keys and unique device-event reference). Validate active membership and branch on mapping, lock config edits, deduplicate server-side, preserve historical mappings on recorded events, report unknown device IDs separately.
- Private-LAN connectivity through an outbound local gateway, not a cloud server probing internal IPs. Supported Hikvision models use the documented ISAPI event read flow; real device/firmware, network, connection test, event direction and physical scan must be accepted before marking hardware complete. Cloud push is a later separately validated adapter. Do not guess IN/OUT or calculate payroll from unverified event times.

## Acceptance
This first slice establishes encrypted platform configuration, provider model-list verification, plan/tenant entitlements, per-user permissions and BluePOS-native platform screen. See [Attendance Machine and local gateway](BLUEPOS_ATTENDANCE_MACHINE.md) for the subsequent device configuration/ingestion slice. Physical-device acceptance, cloud-push provider and specific runtime messaging/AI/realtime workflows remain follow-up milestones. No production deployment. No actual external provider calls were performed in development.

Local update:
```powershell
cd C:\laragon\www\bluepos
git fetch origin
git switch feature/platform-service-integrations
git pull --ff-only origin feature/platform-service-integrations
cd C:\laragon\www\bluepos\backend
php artisan bluepos:migrate-safe
cd C:\laragon\www\bluepos\frontend
npm run typecheck
npm run build
```

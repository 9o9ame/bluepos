# BluePOS platform integrations and attendance milestones

Owner decision (2026-12-30): use BlueMarketing as a **functional reference only**. BluePOS UI follows `PROJECT_UI_DESIGN_SYSTEM.md`, the existing React platform shell, shared grid/buttons/select/modal, and existing RBAC. Avoid unnecessary tables: reuse the existing plan feature, tenant override, membership/role and audit tables.

## A. Platform configuration and entitlement foundation
- Super Admin → Service Integrations: masked, write-only provider fields saved to an encrypted Laravel database column; separate Configure, Test Connection, Enable/Disable. Never read credential values back in frontend or audit, expose through tenant APIs, or store in localStorage. Recent platform MFA and dedicated view/manage permissions required.
- One new table: `platform_service_integrations`, one active configuration per service, provider and credentials in a single encrypted array. Updating a key/provider invalidates previous verification; disabling does not decrypt credentials. Platform login/bootstrap/MFA configuration is not modified.
- Existing Plans feature editor and Tenants → Features overrides can grant service features (default off for all default plans until operator enables). Existing RBAC controls `integrations.<service>.use`, `attendance.view`, `attendance.manage`. Tenant override supersedes plan entitlement, but never global enablement or user permission. A disabled or expired subscription fails closed.
- API `GET /api/settings/service-integrations` only returns status metadata for the active tenant's entitled and permitted services. Actual adapter calls must use `ServiceIntegrationAccess` server-side. Do not pass decrypted credentials into job payloads, responses or logs.
- AI provider connection probes support OpenAI, Groq and Gemini model-list endpoints, with no generated content, fixed hosts, no redirects, strict timeouts and sanitized outcomes. Developer tests use fake responses only. Reference: [OpenAI models](https://developers.openai.com/api/reference/resources/models/methods/list), [Groq models](https://console.groq.com/docs/models), [Gemini models](https://ai.google.dev/api/models).
- SMTP requires authenticated TLS on public SMTP port 465/587, with certificate hostname verification and a pinned public destination; connection test does not send mail. Twilio reads its exact account metadata. Pusher signs its read-only channels request with HMAC. WhatsApp reads the specified business account's phone-number membership. reCAPTCHA verification uses a real manual browser challenge from the configured site key; no challenge bypass. Provider bodies, tokens, and errors are not returned.
- Each provider has a server-side operation adapter through the tenant entitlement/user permission resolver: authenticated SMTP mail, Twilio SMS, WhatsApp approved templates, configured-model AI text, reCAPTCHA response verification and Pusher realtime. Messaging/AI consumers must separately validate the business record, recipient and explicit operator action; these are not generic unrestricted public send endpoints. Pusher is already wired to the existing owner device-approval notification inbox via database configuration (public client key only, signed exact private channel); disconnected/disabled mode retains polling, healthy connection is event-driven.
- Super Admin → Tenants → Services: assign and verify an individual WhatsApp phone number against its WABA using current global provider credentials. Tenant sender IDs must be unique; rotating global credentials invalidates the previous sender verification. Uses encrypted profile + unique sender hash on existing tenant row, **no additional table**. Global setup phone number is never an implicit tenant sender. Tenant → Administration → Available Services shows only plan/override + permitted services.
- Service usage limits reuse existing Plans/Limits and Tenant Limit Overrides (daily attempted calls; default AI 100, Email 100, SMS 30, WhatsApp 30, CAPTCHA 1000; per-user guard and shared-cache atomic reservation). Blank service quota receives safe default, zero denies paid/verification operations; no usage table added. Shared cache with locks required for multi-worker enforcement. AI connection can be verified without a model, but actual text requests require an explicitly configured and verified model. Audit stores service outcome only; no prompt, recipient, content or secrets.
- Login OTP/security SMTP and authentication are not made optional or subject to marketing entitlements. Existing security mail configuration remains as bootstrap/fallback; no old authentication logic is disabled.

## B. Tenant attendance module
- Super Admin allows Attendance Machine through subscription plan or tenant override. Tenant roles grant view/manage. Hide navigation and enforce API checks, including device/gateway ingestion, when entitlement disabled. Platform users never manage tenant biometric credentials or POS terminal approvals as a side effect.
- Tenant Settings → Attendance Machine: tenant/branch-owned machine records with encrypted settings/one-time gateway pairing credentials, device status, employee ID mapping to existing memberships, and immutable attendance logs. Keep authentication devices distinct from attendance hardware. No biometric templates, face images or fingerprint samples in ERP.
- Prefer two tables (device config with small branch-scoped mapping JSON; normalized immutable attendance event rows with tenant/branch/membership foreign keys and unique device-event reference). Validate active membership and branch on mapping, lock config edits, deduplicate server-side, preserve historical mappings on recorded events, report unknown device IDs separately.
- Private-LAN connectivity through an outbound local gateway, not a cloud server probing internal IPs. Supported Hikvision models use the documented ISAPI event read flow; real device/firmware, network, connection test, event direction and physical scan must be accepted before marking hardware complete. Cloud push is an opt-in HTTPS adapter with revocable device-scoped path token; ingress log redaction and actual firmware acceptance required. Do not guess IN/OUT or calculate payroll from unverified event times.

## Acceptance
Platform configuration, provider verification, per-tenant sender binding, permission/plan quotas, database-backed Pusher inbox delivery and server operation adapters are implemented. Physical provider credentials must be configured/tested by the Super Admin; reCAPTCHA requires their manual browser interaction. Business-module actions (e.g. explicit ledger sharing or a full AI assistant) use the adapters but are separate feature workflows. [Attendance Machine implementation and gateway guide](BLUEPOS_ATTENDANCE_MACHINE.md) includes local Digest polling and opt-in HTTPS direct cloud push. Physical device/firmware acceptance remains pending. No production deployment or actual external provider calls in developer tests.

Local update:
```powershell
cd C:\laragon\www\bluepos
if (git status --porcelain) { throw 'Local changes found' }
git fetch origin
git switch main
git pull --ff-only origin main
cd C:\laragon\www\bluepos\backend
php artisan bluepos:migrate-safe
cd C:\laragon\www\bluepos\frontend
npm run typecheck
npm run build
```

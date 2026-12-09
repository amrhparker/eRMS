# e-RMS — Local demonstration

## Requirements and setup
- PHP 8.5 (development version), mysqli, MySQL 8-compatible server and phpMyAdmin.
- PHPMailer dependencies are included in vendor/. Internet access is required for CDN assets and Mailtrap.
- Start MySQL. For a fresh installation only, create an empty database `ermsdb` and import `schema.sql` using phpMyAdmin as root. The dump includes records and a root@localhost view definer. Do not import over the existing cleaned database.
- Check config/database.php against your local database name and credentials (including case on case-sensitive systems). Keep this file private.
- Open PowerShell in the extracted project folder and set the Mailtrap credentials in that same session:

```powershell
$env:ERMS_SMTP_HOST = 'sandbox.smtp.mailtrap.io'
$env:ERMS_SMTP_PORT = '2525'
$env:ERMS_SMTP_USERNAME = 'YOUR_SANDBOX_USERNAME'
$env:ERMS_SMTP_PASSWORD = 'YOUR_SANDBOX_PASSWORD'
php -S 127.0.0.1:8000 router.php
```

Open http://127.0.0.1:8000 and sign in with an authorized existing account. Do not expose this server to a network. Use rotated SMTP credentials if previously disclosed.

## Roles
| Role | Responsibilities |
| --- | --- |
| admin | User registration, password requests, audit log, permitted risk management across PTJs |
| ptj_coordinator | Register risks, edit and resubmit within own PTJ, receive notifications |
| risk_owner | Review assigned risks within own PTJ |
| project_coordinator | Review accepted risks and forward with feedback |
| pengarah_pusat_risiko | Verify forwarded risks |

## Workflow
Perancangan Tindakan → Diterima → Menunggu Pengesahan Pengarah → Disahkan.
The assigned risk owner may instead select Baiki Semula (PTJ coordinator edits and resubmits to Perancangan Tindakan) or Ditolak (terminal). Disahkan is also terminal. Admin does not perform approval transitions.

## Risk scoring and controls
Risk index = likelihood (P6) × maximum of the five impact scores (P1–P5). RENDAH 1–3 (green), SEDERHANA 4–7 (yellow), TINGGI 8–12 (orange), EKSTREM 13–25 (red). New risks record Peristiwa, Punca Utama and Keterangan Impak. Kawalan Sedia Ada and multiple Cadangan Kawalan Tambahan with PIC are supported. Legacy records may lack split descriptions or PICs. The cleaned export retains the legacy average_score column; current scoring uses max_impact.

## Demonstration
Sign in, view dashboard and risk details, demonstrate registration, assigned-owner review, project-coordinator forwarding and director verification using authorized accounts. Reports are printable. Mailtrap captures role-specific sandbox messages for registration, resubmission, acceptance, revision, rejection, forwarding and verification. Actual staff email delivery is disabled. SMTP failure does not undo a saved workflow action.

## Safety and maintenance
Use router.php when starting the local server: it blocks direct HTTP access to configuration, data, vendor, SQL and import scripts. Import scripts are CLI-only in this package; do not rerun bulk import against the cleaned database. Keep backups private: they contain institutional records and password hashes. Stop the server with Ctrl+C. Production hosting, HTTPS, database credential hardening and live email delivery are deferred. This package is not approved for public deployment.

## Email Notifications

The e-RMS email notification module uses PHPMailer and Mailtrap Sandbox for local demonstration.

### Dynamic Recipient Selection

Email recipients are automatically determined based on the risk approval workflow and their registered email addresses in the user table.

| Notification Event | Recipient |
|---|---|
| Risk Registration | Assigned Risk Owner |
| Risk Acceptance | Project Coordinator |
| Risk Correction | Relevant PTJ Coordinator |
| Risk Rejection | Relevant PTJ Coordinator |
| Risk Resubmission | Assigned Risk Owner |
| Risk Forwarding | Director of Risk Centre |
| Risk Verification | Relevant PTJ Coordinator and assigned Risk Owner |

### Email Delivery Mechanism

- Dynamic recipient selection based on role, PTJ and risk ownership.
- Active and non-deleted user accounts only.
- Email address validation and duplicate prevention.
- Individual email delivery for each eligible recipient.
- Separate PHPMailer instances for each recipient.
- A 10-second interval between consecutive recipient emails.
- Sanitized delivery error logging.
- Email delivery failures do not reverse completed risk workflow actions.

### Current Deployment Configuration

- Email provider: Mailtrap Sandbox.
- Deployment environment: Local demonstration.
- Actual external inbox delivery: Disabled.
- SMTP credentials: Configured through environment variables.

### Testing Status

Registration, acceptance, forwarding and verification notifications have been successfully tested through the system interface, including multiple-recipient delivery.

Correction, rejection and resubmission notification triggers were tested during Task 13 but were not independently retested following the dynamic recipient enhancement.


## Admin User Management

The Pengurusan Pengguna module allows administrators to manage registered user accounts directly through the e-RMS interface.

### Features
- Admin-only access.
- User summary cards showing Jumlah Pengguna, Aktif and Pasif.
- Search by name and email.
- Filtering by role and account status.
- Responsive user table with pagination.
- Account activation and deactivation using status toggle switches.
- Confirmation before changing account status.
- Integration with the existing user registration module.

### Security
- Prevention of administrator self-deactivation.
- Protection against deactivating the last active administrator.
- Server-side authorization and CSRF validation.
- Login restrictions for inactive accounts.
- Session validation against current account status.
- Preservation of existing risk records and approval history.

Account deactivation does not permanently delete user information. Inactive accounts can be reactivated by an administrator.

### Database
The module uses the existing `user.status` column. No database schema changes are required.
